use std::collections::HashMap;
use std::path::Path;

use daemon_protocol::Listener;

#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Socket {
    pub address: String,
    pub port: u16,
    pub inode: u64,
    pub uid: u32,
    pub v6: bool,
}

pub fn parse_proc_net_tcp(text: &str, v6: bool) -> Vec<Socket> {
    text.lines()
        .skip(1)
        .filter_map(|line| {
            let parts: Vec<&str> = line.split_whitespace().collect();

            if parts.len() < 10 || parts[3] != "0A" {
                return None;
            }

            let (addr_hex, port_hex) = parts[1].split_once(':')?;
            let port = u16::from_str_radix(port_hex, 16).ok()?;
            let uid = parts[7].parse().ok()?;
            let inode = parts[9].parse().ok()?;

            Some(Socket {
                address: decode_address(addr_hex, v6)?,
                port,
                inode,
                uid,
                v6,
            })
        })
        .collect()
}

fn decode_address(hex: &str, v6: bool) -> Option<String> {
    if v6 {
        if hex.len() != 32 {
            return None;
        }

        let mut bytes = [0u8; 16];

        for (i, chunk) in hex.as_bytes().chunks(8).enumerate() {
            let word = u32::from_str_radix(std::str::from_utf8(chunk).ok()?, 16).ok()?;
            bytes[i * 4..i * 4 + 4].copy_from_slice(&word.to_le_bytes());
        }

        let ip = std::net::Ipv6Addr::from(bytes);

        Some(match ip.to_ipv4_mapped() {
            Some(v4) => v4.to_string(),
            None if ip.is_unspecified() => "::".into(),
            None => ip.to_string(),
        })
    } else {
        let word = u32::from_str_radix(hex, 16).ok()?;

        Some(std::net::Ipv4Addr::from(word.to_le_bytes()).to_string())
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq, Default)]
pub enum ExeStatus {
    #[default]
    Unknown,
    Present,
    Deleted,
    Replaced,
}

impl ExeStatus {
    pub fn is_warning(self) -> bool {
        matches!(self, Self::Deleted | Self::Replaced)
    }
}

#[derive(Debug, Clone, PartialEq, Eq, Default)]
pub struct ProcessInfo {
    pub pid: u32,
    pub exe: Option<String>,
    pub exe_status: ExeStatus,
    pub cgroup: Option<String>,
    pub cmdline: Vec<String>,
    pub cwd: Option<String>,
    pub user: Option<String>,
    pub uid: Option<u32>,
    pub ppid: Option<u32>,
    pub kernel_comm: Option<String>,
    pub pm2_name: Option<String>,
}

impl ProcessInfo {
    pub fn cmdline_text(&self) -> String {
        self.cmdline.join(" ")
    }

    pub fn comm(&self) -> Option<&str> {
        let plain =
            |s: &str| !s.is_empty() && !s.contains(char::is_whitespace) && !s.ends_with(':');

        self.cmdline
            .first()
            .map(String::as_str)
            .filter(|c| plain(c))
            .map(|c| c.rsplit('/').next().unwrap_or(c))
            .or_else(|| self.kernel_comm.as_deref().filter(|c| plain(c)))
            .or_else(|| {
                self.exe
                    .as_deref()
                    .map(|e| e.rsplit('/').next().unwrap_or(e))
            })
            .or(self.kernel_comm.as_deref())
    }
}

pub fn pm2_name_from_environ(raw: &[u8]) -> Option<String> {
    let entries: Vec<&[u8]> = raw.split(|b| *b == 0).collect();
    let under_pm2 = entries
        .iter()
        .any(|e| e.starts_with(b"PM2_HOME=") || e.starts_with(b"pm_id="));

    if !under_pm2 {
        return None;
    }

    entries.iter().find_map(|e| {
        e.strip_prefix(b"name=")
            .map(|v| String::from_utf8_lossy(v).into_owned())
            .filter(|v| !v.is_empty())
    })
}

pub fn parse_cmdline(raw: &[u8]) -> Vec<String> {
    raw.split(|b| *b == 0)
        .filter(|s| !s.is_empty())
        .map(|s| String::from_utf8_lossy(s).into_owned())
        .collect()
}

pub fn parse_status(text: &str) -> (Option<u32>, Option<u32>) {
    let mut uid = None;
    let mut ppid = None;

    for line in text.lines() {
        if let Some(rest) = line.strip_prefix("Uid:") {
            uid = rest.split_whitespace().next().and_then(|v| v.parse().ok());
        } else if let Some(rest) = line.strip_prefix("PPid:") {
            ppid = rest.trim().parse().ok();
        }
    }

    (uid, ppid)
}

pub fn parse_passwd(text: &str) -> HashMap<u32, String> {
    text.lines()
        .filter_map(|line| {
            let mut parts = line.split(':');
            let name = parts.next()?;
            parts.next();
            let uid = parts.next()?.parse().ok()?;
            Some((uid, name.to_string()))
        })
        .collect()
}

#[cfg(target_os = "linux")]
mod executable {
    use std::ffi::OsString;
    use std::os::unix::ffi::{OsStrExt, OsStringExt};
    use std::os::unix::fs::MetadataExt;
    use std::path::{Path, PathBuf};

    use daemon_core::safefs::Dir;

    use super::ExeStatus;

    const DELETED_SUFFIX: &[u8] = b" (deleted)";

    #[derive(Clone, Copy)]
    enum Target {
        Found((u64, u64)),
        Missing,
        Unavailable,
    }

    pub(super) fn status(dir: &Path, raw: &Path, exe_link: &Path) -> ExeStatus {
        let Ok(before) = std::fs::metadata(exe_link) else {
            return ExeStatus::Unknown;
        };
        if std::fs::read_link(exe_link).ok().as_deref() != Some(raw) {
            return ExeStatus::Unknown;
        }
        let Ok(after) = std::fs::metadata(exe_link) else {
            return ExeStatus::Unknown;
        };
        if (before.dev(), before.ino()) != (after.dev(), after.ino()) {
            return ExeStatus::Unknown;
        }

        compare(&dir.join("root"), raw, (after.dev(), after.ino()))
    }

    pub(super) fn compare(root: &Path, raw: &Path, running: (u64, u64)) -> ExeStatus {
        if !raw.is_absolute() {
            return ExeStatus::Unknown;
        }

        let Ok(root_dir) = Dir::open(root) else {
            return ExeStatus::Unknown;
        };
        let literal = target_identity(&root_dir, raw);

        if matches!(literal, Target::Found(id) if id == running) {
            return ExeStatus::Present;
        }

        let trimmed = strip_deleted_suffix(raw).map(|path| target_identity(&root_dir, &path));

        if matches!(trimmed, Some(Target::Found(id)) if id == running) {
            return ExeStatus::Present;
        }

        match (literal, trimmed) {
            (Target::Unavailable, _) => ExeStatus::Unknown,
            (Target::Found(_), Some(Target::Unavailable)) => ExeStatus::Unknown,
            (Target::Found(_), _) => ExeStatus::Replaced,
            (Target::Missing, Some(Target::Unavailable)) => ExeStatus::Unknown,
            (Target::Missing, Some(Target::Found(_))) => ExeStatus::Replaced,
            (Target::Missing, _) => ExeStatus::Deleted,
        }
    }

    fn strip_deleted_suffix(path: &Path) -> Option<PathBuf> {
        let bytes = path.as_os_str().as_bytes();
        let stem = bytes.strip_suffix(DELETED_SUFFIX)?;
        Some(PathBuf::from(OsString::from_vec(stem.to_vec())))
    }

    fn target_identity(root: &Dir, inside: &Path) -> Target {
        let found = match root.locate(inside) {
            Ok(found) => found,
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => return Target::Missing,
            Err(_) => return Target::Unavailable,
        };
        let path = match found.dir.path_through(&found.name) {
            Ok(path) => path,
            Err(_) => return Target::Unavailable,
        };

        match std::fs::symlink_metadata(path) {
            Ok(meta) if meta.is_file() => Target::Found((meta.dev(), meta.ino())),
            Ok(_) => Target::Unavailable,
            Err(e) if e.kind() == std::io::ErrorKind::NotFound => Target::Missing,
            Err(_) => Target::Unavailable,
        }
    }
}

#[cfg(target_os = "linux")]
fn executable_status(dir: &Path, raw: &Path, exe_link: &Path) -> ExeStatus {
    executable::status(dir, raw, exe_link)
}

#[cfg(not(target_os = "linux"))]
fn executable_status(_dir: &Path, _raw: &Path, _exe_link: &Path) -> ExeStatus {
    ExeStatus::Unknown
}

pub fn read_process(proc_root: &Path, pid: u32, users: &HashMap<u32, String>) -> ProcessInfo {
    let dir = proc_root.join(pid.to_string());
    let (uid, ppid) = std::fs::read_to_string(dir.join("status"))
        .map(|t| parse_status(&t))
        .unwrap_or((None, None));
    let exe_link = dir.join("exe");
    let raw_exe = std::fs::read_link(&exe_link).ok();
    let exe_status = raw_exe
        .as_deref()
        .map(|raw| executable_status(&dir, raw, &exe_link))
        .unwrap_or_default();

    ProcessInfo {
        pid,
        exe: raw_exe.map(|p| {
            p.to_string_lossy()
                .trim_end_matches(" (deleted)")
                .to_string()
        }),
        exe_status,
        cgroup: std::fs::read_to_string(dir.join("cgroup")).ok(),
        cmdline: std::fs::read(dir.join("cmdline"))
            .map(|b| parse_cmdline(&b))
            .unwrap_or_default(),
        cwd: std::fs::read_link(dir.join("cwd"))
            .ok()
            .map(|p| p.to_string_lossy().into_owned()),
        user: uid.and_then(|u| users.get(&u).cloned()),
        uid,
        ppid,
        kernel_comm: std::fs::read_to_string(dir.join("comm"))
            .ok()
            .map(|c| c.trim().to_string())
            .filter(|c| !c.is_empty()),
        pm2_name: std::fs::read(dir.join("environ"))
            .ok()
            .and_then(|raw| pm2_name_from_environ(&raw)),
    }
}

pub fn map_inodes_to_pids(
    proc_root: &Path,
    wanted: &[u64],
    max_processes: usize,
) -> HashMap<u64, u32> {
    let mut found = HashMap::new();
    let wanted: std::collections::HashSet<u64> = wanted.iter().copied().collect();

    let Ok(entries) = std::fs::read_dir(proc_root) else {
        return found;
    };
    let mut pids: Vec<u32> = entries
        .filter_map(|e| e.ok()?.file_name().to_str()?.parse().ok())
        .collect();
    pids.sort_unstable_by(|a, b| b.cmp(a));

    for pid in pids.into_iter().take(max_processes) {
        let Ok(fds) = std::fs::read_dir(proc_root.join(pid.to_string()).join("fd")) else {
            continue;
        };

        for fd in fds.flatten() {
            let Ok(target) = std::fs::read_link(fd.path()) else {
                continue;
            };
            let target = target.to_string_lossy();

            if let Some(inode) = target
                .strip_prefix("socket:[")
                .and_then(|s| s.strip_suffix(']'))
                .and_then(|s| s.parse::<u64>().ok())
            {
                if wanted.contains(&inode) {
                    found.entry(inode).or_insert(pid);
                }
            }
        }

        if found.len() == wanted.len() {
            break;
        }
    }

    found
}

pub fn discover(proc_root: &Path) -> (Vec<Listener>, HashMap<u32, ProcessInfo>) {
    let users = std::fs::read_to_string("/etc/passwd")
        .map(|t| parse_passwd(&t))
        .unwrap_or_default();
    let mut sockets = std::fs::read_to_string(proc_root.join("net/tcp"))
        .map(|t| parse_proc_net_tcp(&t, false))
        .unwrap_or_default();
    sockets.extend(
        std::fs::read_to_string(proc_root.join("net/tcp6"))
            .map(|t| parse_proc_net_tcp(&t, true))
            .unwrap_or_default(),
    );

    let inodes: Vec<u64> = sockets.iter().map(|s| s.inode).collect();
    let owners = map_inodes_to_pids(proc_root, &inodes, 20_000);
    let mut processes: HashMap<u32, ProcessInfo> = HashMap::new();

    for pid in owners.values() {
        processes
            .entry(*pid)
            .or_insert_with(|| read_process(proc_root, *pid, &users));
    }

    let owners_only: Vec<u32> = processes.keys().copied().collect();
    for pid in owners_only {
        let mut cursor = processes.get(&pid).and_then(|p| p.ppid);
        let mut hops = 0;

        while let Some(ppid) = cursor {
            if ppid <= 1 || hops > 8 {
                break;
            }

            let parent = processes
                .entry(ppid)
                .or_insert_with(|| read_process(proc_root, ppid, &users));
            cursor = parent.ppid;
            hops += 1;
        }
    }

    let listeners = sockets
        .into_iter()
        .map(|socket| {
            let pid = owners.get(&socket.inode).copied();
            let process = pid.map(|p| {
                processes
                    .entry(p)
                    .or_insert_with(|| read_process(proc_root, p, &users))
                    .clone()
            });

            Listener {
                proto: if socket.v6 {
                    "tcp6".into()
                } else {
                    "tcp".into()
                },
                address: socket.address,
                port: socket.port,
                pid,
                exe: process.as_ref().and_then(|p| p.exe.clone()),
                user: process
                    .as_ref()
                    .and_then(|p| p.user.clone())
                    .or_else(|| users.get(&socket.uid).cloned()),
                cmdline: process
                    .as_ref()
                    .map(|p| p.cmdline_text())
                    .filter(|c| !c.is_empty()),
            }
        })
        .collect();

    (dedupe(listeners), processes)
}

fn dedupe(listeners: Vec<Listener>) -> Vec<Listener> {
    let mut seen = std::collections::HashSet::new();

    listeners
        .into_iter()
        .filter(|l| seen.insert((l.port, l.pid, l.address.clone())))
        .collect()
}

#[cfg(test)]
mod tests {
    use super::*;

    const TCP: &str = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n   0: 00000000:0050 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 12345 1 0000000000000000 100 0 0 10 0\n   1: 0100007F:1538 00000000:0000 0A 00000000:00000000 00:00000000 00000000   999        0 67890 1 0000000000000000 100 0 0 10 0\n   2: 0100007F:E4B2 0100007F:0050 01 00000000:00000000 00:00000000 00000000  1000        0 11111 1 0000000000000000 20 4 30 10 -1\n";

    #[test]
    fn parses_listening_tcp4_sockets_only() {
        let sockets = parse_proc_net_tcp(TCP, false);

        assert_eq!(sockets.len(), 2);
        assert_eq!(
            sockets[0],
            Socket {
                address: "0.0.0.0".into(),
                port: 80,
                inode: 12345,
                uid: 0,
                v6: false
            }
        );
        assert_eq!(sockets[1].address, "127.0.0.1");
        assert_eq!(sockets[1].port, 5432);
        assert_eq!(sockets[1].uid, 999);
    }

    #[test]
    fn decodes_v6_and_mapped_v4_addresses() {
        let text = "  sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n   0: 00000000000000000000000000000000:01BB 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 555 1 0000000000000000 100 0 0 10 0\n   1: 0000000000000000FFFF00000100007F:1F90 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000  1000        0 556 1 0000000000000000 100 0 0 10 0\n";
        let sockets = parse_proc_net_tcp(text, true);

        assert_eq!(sockets[0].address, "::");
        assert_eq!(sockets[0].port, 443);
        assert_eq!(sockets[1].address, "127.0.0.1");
        assert_eq!(sockets[1].port, 8080);
    }

    #[test]
    fn splits_cmdline_on_nul() {
        assert_eq!(
            parse_cmdline(b"/usr/bin/node\0server.js\0--port=3000\0"),
            vec!["/usr/bin/node", "server.js", "--port=3000"]
        );
    }

    #[test]
    fn reads_uid_and_ppid_from_status() {
        assert_eq!(
            parse_status("Name:\tnginx\nPPid:\t1\nUid:\t33\t33\t33\t33\n"),
            (Some(33), Some(1))
        );
    }

    #[test]
    fn maps_passwd_uids_to_names() {
        let users = parse_passwd(
            "root:x:0:0:root:/root:/bin/bash\nwww-data:x:33:33::/var/www:/usr/sbin/nologin\n",
        );

        assert_eq!(users[&33], "www-data");
    }

    #[test]
    fn maps_socket_inodes_to_pids_from_a_fake_proc() {
        let dir = tempfile::tempdir().unwrap();
        let fd_dir = dir.path().join("4242").join("fd");
        std::fs::create_dir_all(&fd_dir).unwrap();
        std::os::unix::fs::symlink("socket:[12345]", fd_dir.join("3")).unwrap();
        std::os::unix::fs::symlink("/dev/null", fd_dir.join("0")).unwrap();

        let owners = map_inodes_to_pids(dir.path(), &[12345, 99999], 100);

        assert_eq!(owners.get(&12345), Some(&4242));
        assert_eq!(owners.get(&99999), None);
    }

    #[test]
    fn the_program_name_prefers_the_argument_over_a_multicall_binary() {
        let redis = ProcessInfo {
            exe: Some("/usr/bin/redis-check-rdb".into()),
            cmdline: vec!["redis-server 127.0.0.1:6379".into()],
            kernel_comm: Some("redis-server".into()),
            ..Default::default()
        };
        assert_eq!(redis.comm(), Some("redis-server"));

        let nginx = ProcessInfo {
            exe: Some("/usr/sbin/nginx".into()),
            cmdline: vec!["nginx: master process nginx".into()],
            kernel_comm: Some("nginx".into()),
            ..Default::default()
        };
        assert_eq!(nginx.comm(), Some("nginx"));

        let titled = ProcessInfo {
            exe: Some("/usr/bin/node".into()),
            cmdline: vec!["node /srv/app/server.js".into()],
            kernel_comm: Some("node /srv/app/s".into()),
            ..Default::default()
        };
        assert_eq!(titled.comm(), Some("node"));

        let plain = ProcessInfo {
            exe: Some("/usr/lib/postgresql/15/bin/postgres".into()),
            cmdline: vec!["/usr/lib/postgresql/15/bin/postgres".into(), "-D".into()],
            ..Default::default()
        };
        assert_eq!(plain.comm(), Some("postgres"));
    }

    #[test]
    fn only_pm2_s_app_name_is_taken_from_the_environment() {
        assert_eq!(
            pm2_name_from_environ(b"PATH=/bin\0PM2_HOME=/root/.pm2\0name=shop-api\0SECRET=x\0"),
            Some("shop-api".into())
        );
        assert_eq!(pm2_name_from_environ(b"PATH=/bin\0name=shop-api\0"), None);
    }

    #[cfg(target_os = "linux")]
    fn fake_process(
        tmp: &Path,
        pid: u32,
        exe_name: &str,
    ) -> (std::path::PathBuf, std::path::PathBuf) {
        let proc_root = tmp.join("proc");
        let dir = proc_root.join(pid.to_string());
        std::fs::create_dir_all(&dir).unwrap();
        std::fs::write(dir.join("cmdline"), b"nginx\0").unwrap();

        let raw_exe = tmp.join("bin").join(exe_name);
        std::fs::create_dir_all(raw_exe.parent().unwrap()).unwrap();
        std::fs::write(&raw_exe, b"fixture binary").unwrap();
        std::os::unix::fs::symlink(&raw_exe, dir.join("exe")).unwrap();

        (proc_root, raw_exe)
    }

    #[cfg(target_os = "linux")]
    fn process_root_target(proc_root: &Path, pid: u32, raw: &Path) -> std::path::PathBuf {
        proc_root
            .join(pid.to_string())
            .join("root")
            .join(raw.strip_prefix("/").unwrap())
    }

    #[cfg(target_os = "linux")]
    fn classify_listener(
        proc_root: &Path,
        pid: u32,
    ) -> (ProcessInfo, daemon_protocol::DiscoveredService) {
        let info = read_process(proc_root, pid, &std::collections::HashMap::new());
        let mut findings = crate::classify::Findings::default();
        findings.processes.insert(pid, info.clone());
        findings.listeners.push(Listener {
            proto: "tcp".into(),
            address: "0.0.0.0".into(),
            port: 8080,
            pid: Some(pid),
            exe: None,
            user: None,
            cmdline: None,
        });
        let classified = crate::classify::classify(&findings);

        (info, classified.services.into_iter().next().unwrap())
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn matching_process_root_identity_wins_over_a_missing_or_different_host_path() {
        use std::os::unix::fs::MetadataExt;

        let tmp = tempfile::tempdir().unwrap();
        let root = tmp.path().join("root");
        let raw = tmp.path().join("outside/bin/nginx");
        let inside = root.join(raw.strip_prefix("/").unwrap());
        std::fs::create_dir_all(inside.parent().unwrap()).unwrap();
        std::fs::write(&inside, b"process-root executable").unwrap();
        let meta = std::fs::metadata(&inside).unwrap();
        let running = (meta.dev(), meta.ino());

        assert!(!raw.exists());
        assert_eq!(
            super::executable::compare(&root, &raw, running),
            ExeStatus::Present
        );

        std::fs::create_dir_all(raw.parent().unwrap()).unwrap();
        std::fs::write(&raw, b"different host file").unwrap();
        let host = std::fs::metadata(&raw).unwrap();
        assert_ne!((host.dev(), host.ino()), running);
        assert_eq!(
            super::executable::compare(&root, &raw, running),
            ExeStatus::Present
        );
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn a_fake_process_root_with_matching_identity_is_classified_without_a_warning() {
        let tmp = tempfile::tempdir().unwrap();
        let pid = 4242;
        let (proc_root, raw) = fake_process(tmp.path(), pid, "nginx");
        let target = process_root_target(&proc_root, pid, &raw);
        std::fs::create_dir_all(target.parent().unwrap()).unwrap();
        std::fs::hard_link(&raw, &target).unwrap();

        let (info, service) = classify_listener(&proc_root, pid);

        assert_eq!(info.exe_status, ExeStatus::Present);
        assert!(!service.details.contains_key("warning"));
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn a_literal_deleted_suffix_filename_still_matches_its_identity() {
        let tmp = tempfile::tempdir().unwrap();
        let pid = 4243;
        let (proc_root, raw) = fake_process(tmp.path(), pid, "nginx (deleted)");
        let target = process_root_target(&proc_root, pid, &raw);
        std::fs::create_dir_all(target.parent().unwrap()).unwrap();
        std::fs::hard_link(&raw, &target).unwrap();

        let (info, service) = classify_listener(&proc_root, pid);

        assert_eq!(info.exe_status, ExeStatus::Present);
        assert!(!service.details.contains_key("warning"));
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn deleted_and_replaced_executables_warn_from_namespace_identity() {
        let tmp = tempfile::tempdir().unwrap();

        let deleted_pid = 4244;
        let (deleted_proc, deleted_raw) = fake_process(tmp.path(), deleted_pid, "nginx");
        std::fs::create_dir_all(
            process_root_target(&deleted_proc, deleted_pid, &deleted_raw)
                .parent()
                .unwrap(),
        )
        .unwrap();
        let (deleted_info, deleted_service) = classify_listener(&deleted_proc, deleted_pid);
        assert_eq!(deleted_info.exe_status, ExeStatus::Deleted);
        assert_eq!(
            deleted_service.details.get("warning").map(String::as_str),
            Some("binary has been deleted or replaced on disk; a restart may fail")
        );

        let marker_pid = 4245;
        let (marker_proc, marker_raw) = fake_process(tmp.path(), marker_pid, "nginx (deleted)");
        std::fs::create_dir_all(
            process_root_target(&marker_proc, marker_pid, &marker_raw)
                .parent()
                .unwrap(),
        )
        .unwrap();
        let (marker_info, marker_service) = classify_listener(&marker_proc, marker_pid);
        assert_eq!(marker_info.exe_status, ExeStatus::Deleted);
        assert!(marker_service.details.contains_key("warning"));

        let replaced_pid = 4246;
        let (replaced_proc, replaced_raw) = fake_process(tmp.path(), replaced_pid, "nginx");
        let replaced_target = process_root_target(&replaced_proc, replaced_pid, &replaced_raw);
        std::fs::create_dir_all(replaced_target.parent().unwrap()).unwrap();
        std::fs::write(&replaced_target, b"new executable at the same name").unwrap();
        let (replaced_info, replaced_service) = classify_listener(&replaced_proc, replaced_pid);
        assert_eq!(replaced_info.exe_status, ExeStatus::Replaced);
        assert!(replaced_service.details.contains_key("warning"));
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn unavailable_root_or_metadata_is_unknown_and_never_a_deleted_warning() {
        use std::os::unix::ffi::OsStringExt;

        let tmp = tempfile::tempdir().unwrap();

        let missing_root_pid = 4247;
        let (missing_root_proc, _) = fake_process(tmp.path(), missing_root_pid, "nginx");
        let (missing_root_info, missing_root_service) =
            classify_listener(&missing_root_proc, missing_root_pid);
        assert_eq!(missing_root_info.exe_status, ExeStatus::Unknown);
        assert!(!missing_root_service.details.contains_key("warning"));

        let dangling_pid = 4248;
        let dangling_proc = tmp.path().join("proc");
        let dangling_dir = dangling_proc.join(dangling_pid.to_string());
        std::fs::create_dir_all(dangling_dir.join("root")).unwrap();
        std::fs::write(dangling_dir.join("cmdline"), b"nginx\0").unwrap();
        std::os::unix::fs::symlink(
            "/athelnos-disc01-fixture/absent/exe",
            dangling_dir.join("exe"),
        )
        .unwrap();
        let (dangling_info, dangling_service) = classify_listener(&dangling_proc, dangling_pid);
        assert_eq!(dangling_info.exe_status, ExeStatus::Unknown);
        assert!(!dangling_service.details.contains_key("warning"));

        let root = tmp.path().join("loop-root");
        std::fs::create_dir_all(&root).unwrap();
        std::os::unix::fs::symlink("loop", root.join("loop")).unwrap();
        let raw = std::path::PathBuf::from("/loop/bin/nginx");
        assert_eq!(
            super::executable::compare(&root, &raw, (0, 0)),
            ExeStatus::Unknown
        );

        let relative = std::path::Path::new("bin/nginx");
        assert_eq!(
            super::executable::compare(&root, relative, (0, 0)),
            ExeStatus::Unknown
        );

        let non_utf8_name = std::ffi::OsString::from_vec(b"nginx-\xff".to_vec());
        let non_utf8_raw = std::path::PathBuf::from("/opt/bin").join(&non_utf8_name);
        let non_utf8_inside = root.join(non_utf8_raw.strip_prefix("/").unwrap());
        std::fs::create_dir_all(non_utf8_inside.parent().unwrap()).unwrap();
        std::fs::write(&non_utf8_inside, b"non utf8 fixture").unwrap();
        use std::os::unix::fs::MetadataExt;
        let meta = std::fs::metadata(&non_utf8_inside).unwrap();
        assert_eq!(
            super::executable::compare(&root, &non_utf8_raw, (meta.dev(), meta.ino())),
            ExeStatus::Present
        );
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn a_process_root_symlink_never_escapes_to_the_host_filesystem() {
        use std::os::unix::fs::MetadataExt;

        let tmp = tempfile::tempdir().unwrap();
        let outside_dir = tmp.path().join("outside/bin");
        std::fs::create_dir_all(&outside_dir).unwrap();
        let outside = outside_dir.join("nginx");
        std::fs::write(&outside, b"host file that must not be reached").unwrap();
        let meta = std::fs::metadata(&outside).unwrap();

        let first = outside_dir
            .components()
            .find_map(|component| match component {
                std::path::Component::Normal(name) => Some(name.to_string_lossy().into_owned()),
                _ => None,
            });
        let mut alias = "disc01-root-link".to_string();
        while first.as_deref() == Some(alias.as_str()) {
            alias.push('-');
        }

        let root = tmp.path().join("root");
        std::fs::create_dir_all(&root).unwrap();
        std::os::unix::fs::symlink(&outside_dir, root.join(&alias)).unwrap();

        let raw = std::path::PathBuf::from(format!("/{alias}/nginx"));
        let unconfined = root.join(raw.strip_prefix("/").unwrap());
        let reached = std::fs::metadata(&unconfined).unwrap();
        assert_eq!((reached.dev(), reached.ino()), (meta.dev(), meta.ino()));

        assert_eq!(
            super::executable::compare(&root, &raw, (meta.dev(), meta.ino())),
            ExeStatus::Deleted
        );
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn read_process_captures_the_cgroup_for_owner_correlation() {
        let tmp = tempfile::tempdir().unwrap();
        let pid = 4249;
        let (proc_root, _) = fake_process(tmp.path(), pid, "nginx");
        let id = "a".repeat(64);
        std::fs::write(
            proc_root.join(pid.to_string()).join("cgroup"),
            format!("0::/system.slice/docker-{id}.scope\n"),
        )
        .unwrap();

        let info = read_process(&proc_root, pid, &std::collections::HashMap::new());

        let expected = format!("0::/system.slice/docker-{id}.scope\n");
        assert_eq!(info.cgroup.as_deref(), Some(expected.as_str()));
    }
}
