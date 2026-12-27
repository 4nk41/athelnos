use std::path::Path;

use daemon_protocol::{DriveHealth, DriveHealthState, DriveKind, DriveStatus};

const MAX_DRIVES: usize = 32;
const MAX_TEXT: usize = 128;
#[cfg(target_os = "linux")]
const IO_TIMEOUT_MS: u32 = 2_000;

/// Collect read-only health for the machine's physical drives. Linux sysfs
/// gives identity and temperature; bounded NVMe admin and ATA pass-through
/// ioctls read the SMART/health logs. Nothing is written or tested.
pub fn collect(now_ts: i64) -> Vec<DriveHealth> {
    collect_from(Path::new("/sys/block"), Path::new("/dev"), now_ts)
}

pub fn collect_from(sys_block: &Path, dev_dir: &Path, now_ts: i64) -> Vec<DriveHealth> {
    #[cfg(target_os = "linux")]
    {
        let mut names: Vec<String> = std::fs::read_dir(sys_block)
            .map(|entries| {
                entries
                    .filter_map(|e| e.ok())
                    .filter_map(|e| e.file_name().into_string().ok())
                    .filter(|name| is_physical(name))
                    .collect()
            })
            .unwrap_or_default();
        names.sort();
        names.truncate(MAX_DRIVES);

        names
            .into_iter()
            .map(|raw| {
                let sys = sys_block.join(&raw);
                let dev = dev_dir.join(&raw);
                probe(&sys, &dev, &raw, now_ts)
            })
            .collect()
    }

    #[cfg(not(target_os = "linux"))]
    {
        let _ = (sys_block, dev_dir, now_ts);
        Vec::new()
    }
}

fn is_physical(name: &str) -> bool {
    if name.starts_with("nvme") {
        return name.contains('n');
    }
    name.starts_with("sd")
        || name.starts_with("hd")
        || name.starts_with("vd")
        || name.starts_with("xvd")
}

fn kind_for(name: &str) -> DriveKind {
    if name.starts_with("nvme") {
        DriveKind::Nvme
    } else {
        DriveKind::Sata
    }
}

pub fn status_for_errno(errno: i32) -> DriveStatus {
    match errno {
        libc::EACCES | libc::EPERM => DriveStatus::PermissionDenied,
        libc::ENOTTY | libc::EINVAL | libc::ENOSYS | libc::EOPNOTSUPP => DriveStatus::Unsupported,
        _ => DriveStatus::Error,
    }
}

enum ProbeFailure {
    Unsupported(String),
    PermissionDenied(String),
    Error(String),
}

impl ProbeFailure {
    fn from_errno(action: &str, errno: i32) -> Self {
        match status_for_errno(errno) {
            DriveStatus::PermissionDenied => {
                Self::PermissionDenied(format!("{action}: permission denied (os error {errno})"))
            }
            DriveStatus::Unsupported => {
                Self::Unsupported(format!("{action}: not supported by this device"))
            }
            _ => Self::Error(format!("{action} failed (os error {errno})")),
        }
    }

    fn into_parts(self) -> (DriveStatus, String) {
        match self {
            Self::Unsupported(detail) => (DriveStatus::Unsupported, detail),
            Self::PermissionDenied(detail) => (DriveStatus::PermissionDenied, detail),
            Self::Error(detail) => (DriveStatus::Error, detail),
        }
    }
}

fn probe(sys: &Path, dev: &Path, raw_name: &str, now_ts: i64) -> DriveHealth {
    let kind = kind_for(raw_name);
    let model =
        read_text(&sys.join("device/model")).or_else(|| read_text(&sys.join("device/name")));
    let serial = read_text(&sys.join("device/serial"))
        .or_else(|| read_text(&sys.join("serial")))
        .or_else(|| read_text(&sys.join("device/wwid")))
        .or_else(|| read_text(&sys.join("wwid")));
    let mut temperature_c = hwmon_temperature(sys);
    let mut health = DriveHealthState::Unknown;
    let mut reallocated_sectors = None;
    let mut pending_sectors = None;
    let mut uncorrectable_sectors = None;
    let mut media_errors = None;
    let mut critical_warning = None;
    let mut status = DriveStatus::Error;
    let mut detail = None;

    match kind {
        DriveKind::Nvme => match read_nvme_smart(dev) {
            Ok(data) => match parse_nvme_smart(&data) {
                Some(smart) => {
                    health = nvme_health(&smart);
                    media_errors = Some(smart.media_errors);
                    critical_warning = Some(smart.critical_warning);
                    if temperature_c.is_none() {
                        temperature_c = smart.temperature_c;
                    }
                    status = DriveStatus::Supported;
                }
                None => {
                    detail = Some("unrecognized NVMe health data".into());
                }
            },
            Err(failure) => {
                let (st, message) = failure.into_parts();
                status = st;
                detail = Some(message);
            }
        },
        DriveKind::Sata => match read_ata_smart(dev) {
            Ok(data) => match parse_ata_smart(&data) {
                Some(smart) => {
                    health = ata_health(&smart);
                    reallocated_sectors = smart.reallocated_sectors;
                    pending_sectors = smart.pending_sectors;
                    uncorrectable_sectors = smart.uncorrectable_sectors;
                    if temperature_c.is_none() {
                        temperature_c = smart.temperature_c;
                    }
                    status = DriveStatus::Supported;
                }
                None => {
                    detail = Some("unrecognized SMART data".into());
                }
            },
            Err(failure) => {
                let (st, message) = failure.into_parts();
                status = st;
                detail = Some(message);
            }
        },
    }

    DriveHealth {
        name: format!("/dev/{raw_name}"),
        model,
        serial,
        kind,
        health,
        temperature_c,
        reallocated_sectors,
        pending_sectors,
        uncorrectable_sectors,
        media_errors,
        critical_warning,
        status,
        detail,
        observed_at: now_ts,
    }
}

fn read_text(path: &Path) -> Option<String> {
    let text = std::fs::read_to_string(path).ok()?;
    let cleaned: String = text.chars().filter(|c| !c.is_control()).collect();
    let trimmed = cleaned.trim();
    if trimmed.is_empty() {
        None
    } else {
        Some(trimmed.chars().take(MAX_TEXT).collect())
    }
}

fn hwmon_temperature(sys: &Path) -> Option<i32> {
    for base in [sys.join("device/hwmon"), sys.join("hwmon")] {
        let Ok(entries) = std::fs::read_dir(&base) else {
            continue;
        };
        let mut dirs: Vec<_> = entries.filter_map(|e| e.ok()).map(|e| e.path()).collect();
        dirs.sort();
        for dir in dirs {
            if let Some(temp) = read_hwmon_dir(&dir) {
                return Some(temp);
            }
        }
    }
    None
}

fn read_hwmon_dir(dir: &Path) -> Option<i32> {
    let entries = std::fs::read_dir(dir).ok()?;
    let mut inputs: Vec<_> = entries
        .filter_map(|e| e.ok())
        .map(|e| e.file_name().to_string_lossy().into_owned())
        .filter(|name| name.starts_with("temp") && name.ends_with("_input"))
        .collect();
    inputs.sort_by_key(|name| if name == "temp1_input" { 0 } else { 1 });

    for name in inputs {
        let Some(raw) = std::fs::read_to_string(dir.join(name))
            .ok()
            .and_then(|t| t.trim().parse::<i64>().ok())
        else {
            continue;
        };
        let celsius = if raw.abs() >= 1_000 { raw / 1_000 } else { raw };
        if let Ok(temp) = i32::try_from(celsius) {
            if (-50..=150).contains(&temp) {
                return Some(temp);
            }
        }
    }
    None
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct NvmeSmart {
    pub critical_warning: u32,
    pub temperature_c: Option<i32>,
    pub media_errors: u64,
}

pub fn parse_nvme_smart(data: &[u8]) -> Option<NvmeSmart> {
    if data.len() < 512 {
        return None;
    }
    let raw_temp = u16::from_le_bytes([data[1], data[2]]);
    let temperature_c = (200..=450)
        .contains(&raw_temp)
        .then(|| raw_temp as i32 - 273);
    let mut media = [0u8; 16];
    media.copy_from_slice(&data[160..176]);
    let media_errors = u64::from_le_bytes(media[..8].try_into().ok()?);

    Some(NvmeSmart {
        critical_warning: u32::from(data[0]),
        temperature_c,
        media_errors,
    })
}

fn nvme_health(smart: &NvmeSmart) -> DriveHealthState {
    if smart.critical_warning != 0 || smart.media_errors > 0 {
        DriveHealthState::Failing
    } else {
        DriveHealthState::Ok
    }
}

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct AtaSmart {
    pub reallocated_sectors: Option<u64>,
    pub pending_sectors: Option<u64>,
    pub uncorrectable_sectors: Option<u64>,
    pub temperature_c: Option<i32>,
}

pub fn parse_ata_smart(data: &[u8]) -> Option<AtaSmart> {
    if data.len() < 512 {
        return None;
    }
    let mut found = false;
    let mut reallocated_sectors = None;
    let mut pending_sectors = None;
    let mut uncorrectable_sectors = None;
    let mut temperature_c = None;

    for index in 0..30 {
        let offset = 2 + index * 12;
        let id = data[offset];
        if id == 0 {
            continue;
        }
        found = true;
        let raw = u64::from_le_bytes([
            data[offset + 5],
            data[offset + 6],
            data[offset + 7],
            data[offset + 8],
            data[offset + 9],
            data[offset + 10],
            0,
            0,
        ]);
        match id {
            5 => reallocated_sectors = Some(raw),
            197 => pending_sectors = Some(raw),
            198 => uncorrectable_sectors = Some(raw),
            190 | 194 => {
                let temp = data[offset + 5] as i32;
                if temperature_c.is_none() && (0..=120).contains(&temp) && temp > 0 {
                    temperature_c = Some(temp);
                }
            }
            _ => {}
        }
    }

    if !found {
        return None;
    }

    Some(AtaSmart {
        reallocated_sectors,
        pending_sectors,
        uncorrectable_sectors,
        temperature_c,
    })
}

fn ata_health(smart: &AtaSmart) -> DriveHealthState {
    let counters = [
        smart.reallocated_sectors,
        smart.pending_sectors,
        smart.uncorrectable_sectors,
    ];
    if counters.iter().all(Option::is_none) {
        return DriveHealthState::Unknown;
    }
    if counters.iter().flatten().any(|value| *value > 0) {
        DriveHealthState::Failing
    } else {
        DriveHealthState::Ok
    }
}

#[cfg(target_os = "linux")]
use std::fs::{File, OpenOptions};
#[cfg(target_os = "linux")]
use std::os::unix::io::AsRawFd;

#[cfg(target_os = "linux")]
fn open_device(path: &Path) -> Result<File, ProbeFailure> {
    OpenOptions::new()
        .read(true)
        .open(path)
        .map_err(|e| ProbeFailure::from_errno("open device", e.raw_os_error().unwrap_or(0)))
}

#[cfg(target_os = "linux")]
#[repr(C)]
struct NvmeAdminCmd {
    opcode: u8,
    flags: u8,
    rsvd1: u16,
    nsid: u32,
    cdw2: u32,
    cdw3: u32,
    metadata: u64,
    addr: u64,
    metadata_len: u32,
    data_len: u32,
    cdw10: u32,
    cdw11: u32,
    cdw12: u32,
    cdw13: u32,
    cdw14: u32,
    cdw15: u32,
    timeout_ms: u32,
    result: u32,
}

#[cfg(target_os = "linux")]
const NVME_IOCTL_ADMIN_CMD: libc::Ioctl = 0xC048_4E41_u32 as libc::Ioctl;

#[cfg(target_os = "linux")]
fn read_nvme_smart(dev: &Path) -> Result<Vec<u8>, ProbeFailure> {
    let file = open_device(dev)?;
    let mut log = vec![0u8; 512];
    let mut cmd = NvmeAdminCmd {
        opcode: 0x02,
        flags: 0,
        rsvd1: 0,
        nsid: u32::MAX,
        cdw2: 0,
        cdw3: 0,
        metadata: 0,
        addr: log.as_mut_ptr() as u64,
        metadata_len: 0,
        data_len: 512,
        cdw10: 0x007F_0002,
        cdw11: 0,
        cdw12: 0,
        cdw13: 0,
        cdw14: 0,
        cdw15: 0,
        timeout_ms: IO_TIMEOUT_MS,
        result: 0,
    };
    let ret = unsafe {
        libc::ioctl(
            file.as_raw_fd(),
            NVME_IOCTL_ADMIN_CMD,
            &mut cmd as *mut NvmeAdminCmd,
        )
    };
    if ret < 0 {
        let errno = std::io::Error::last_os_error().raw_os_error().unwrap_or(0);
        return Err(ProbeFailure::from_errno("NVMe health read", errno));
    }
    if cmd.result != 0 {
        return Err(ProbeFailure::Unsupported(
            "NVMe health log request was refused".into(),
        ));
    }
    Ok(log)
}

#[cfg(target_os = "linux")]
#[repr(C)]
struct SgIoHdr {
    interface_id: libc::c_int,
    dxfer_direction: libc::c_int,
    cmd_len: libc::c_uchar,
    mx_sb_len: libc::c_uchar,
    iovec_count: libc::c_ushort,
    dxfer_len: libc::c_uint,
    dxferp: *mut libc::c_void,
    cmdp: *mut libc::c_uchar,
    sbp: *mut libc::c_uchar,
    timeout: libc::c_uint,
    flags: libc::c_uint,
    pack_id: libc::c_int,
    usr_ptr: *mut libc::c_void,
    status: libc::c_uchar,
    masked_status: libc::c_uchar,
    msg_status: libc::c_uchar,
    sb_len_wr: libc::c_uchar,
    host_status: libc::c_ushort,
    driver_status: libc::c_ushort,
    resid: libc::c_int,
    duration: libc::c_uint,
    info: libc::c_uint,
}

#[cfg(target_os = "linux")]
const SG_IO: libc::Ioctl = 0x2285;

#[cfg(target_os = "linux")]
fn read_ata_smart(dev: &Path) -> Result<Vec<u8>, ProbeFailure> {
    let file = open_device(dev)?;
    let mut data = vec![0u8; 512];
    let mut cdb = [0u8; 12];
    cdb[0] = 0xA1;
    cdb[1] = 4 << 1;
    cdb[2] = (1 << 3) | 2;
    cdb[3] = 0xD0;
    cdb[4] = 1;
    cdb[6] = 0x4F;
    cdb[7] = 0xC2;
    cdb[8] = 0xA0;
    cdb[9] = 0xB0;
    let mut sense = [0u8; 32];
    let mut hdr = SgIoHdr {
        interface_id: 0x53,
        dxfer_direction: -3,
        cmd_len: cdb.len() as u8,
        mx_sb_len: sense.len() as u8,
        iovec_count: 0,
        dxfer_len: data.len() as u32,
        dxferp: data.as_mut_ptr() as *mut libc::c_void,
        cmdp: cdb.as_mut_ptr(),
        sbp: sense.as_mut_ptr(),
        timeout: IO_TIMEOUT_MS,
        flags: 0,
        pack_id: 0,
        usr_ptr: std::ptr::null_mut(),
        status: 0,
        masked_status: 0,
        msg_status: 0,
        sb_len_wr: 0,
        host_status: 0,
        driver_status: 0,
        resid: 0,
        duration: 0,
        info: 0,
    };
    let ret = unsafe { libc::ioctl(file.as_raw_fd(), SG_IO, &mut hdr as *mut SgIoHdr) };
    if ret < 0 {
        let errno = std::io::Error::last_os_error().raw_os_error().unwrap_or(0);
        return Err(ProbeFailure::from_errno("SMART read", errno));
    }
    if hdr.status != 0 || hdr.host_status != 0 || hdr.driver_status != 0 {
        let written = (hdr.sb_len_wr as usize).min(sense.len());
        let key = sense_key(&sense[..written]);
        if hdr.host_status == 0x05 || hdr.status == 0x02 && key == 0x05 {
            return Err(ProbeFailure::Unsupported(
                "SMART is not supported by this device".into(),
            ));
        }
        return Err(ProbeFailure::Error(format!(
            "SMART request failed (status {:#x}, host {:#x})",
            hdr.status, hdr.host_status
        )));
    }
    Ok(data)
}

#[cfg(target_os = "linux")]
fn sense_key(sense: &[u8]) -> u8 {
    match sense.first().map(|b| b & 0x7f) {
        Some(0x72) | Some(0x73) => sense.get(1).map(|b| b & 0x0f).unwrap_or(0),
        Some(0x70) | Some(0x71) => sense.get(2).map(|b| b & 0x0f).unwrap_or(0),
        _ => 0,
    }
}

#[cfg(not(target_os = "linux"))]
fn read_nvme_smart(_dev: &Path) -> Result<Vec<u8>, ProbeFailure> {
    Err(ProbeFailure::Unsupported(
        "drive health is only available on Linux".into(),
    ))
}

#[cfg(not(target_os = "linux"))]
fn read_ata_smart(_dev: &Path) -> Result<Vec<u8>, ProbeFailure> {
    Err(ProbeFailure::Unsupported(
        "drive health is only available on Linux".into(),
    ))
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn nvme_smart_log_parses_temperature_and_media_errors() {
        let mut data = vec![0u8; 512];
        data[0] = 0;
        let temp: u16 = 311;
        data[1..3].copy_from_slice(&temp.to_le_bytes());
        data[160..168].copy_from_slice(&7u64.to_le_bytes());
        let smart = parse_nvme_smart(&data).unwrap();
        assert_eq!(smart.critical_warning, 0);
        assert_eq!(smart.temperature_c, Some(38));
        assert_eq!(smart.media_errors, 7);
        assert_eq!(nvme_health(&smart), DriveHealthState::Failing);

        data[160..168].copy_from_slice(&0u64.to_le_bytes());
        let healthy = parse_nvme_smart(&data).unwrap();
        assert_eq!(nvme_health(&healthy), DriveHealthState::Ok);

        data[0] = 0x04;
        let warned = parse_nvme_smart(&data).unwrap();
        assert_eq!(nvme_health(&warned), DriveHealthState::Failing);

        assert!(parse_nvme_smart(&[0u8; 16]).is_none());
    }

    #[test]
    fn ata_smart_attributes_parse_and_assess_health() {
        let mut data = vec![0u8; 512];
        let write_attr = |data: &mut [u8], slot: usize, id: u8, raw: u64| {
            let off = 2 + slot * 12;
            data[off] = id;
            data[off + 3] = 100;
            data[off + 4] = 100;
            data[off + 5..off + 11].copy_from_slice(&raw.to_le_bytes()[..6]);
        };
        write_attr(&mut data, 0, 5, 0);
        write_attr(&mut data, 1, 197, 0);
        write_attr(&mut data, 2, 198, 0);
        // Temperature attribute 194 stores the current value in raw byte 0.
        write_attr(&mut data, 3, 194, 37);

        let smart = parse_ata_smart(&data).unwrap();
        assert_eq!(smart.reallocated_sectors, Some(0));
        assert_eq!(smart.pending_sectors, Some(0));
        assert_eq!(smart.uncorrectable_sectors, Some(0));
        assert_eq!(smart.temperature_c, Some(37));
        assert_eq!(ata_health(&smart), DriveHealthState::Ok);

        write_attr(&mut data, 1, 197, 2);
        let bad = parse_ata_smart(&data).unwrap();
        assert_eq!(bad.pending_sectors, Some(2));
        assert_eq!(ata_health(&bad), DriveHealthState::Failing);

        let mut unknown = vec![0u8; 512];
        write_attr(&mut unknown, 0, 190, 30);
        let unknown = parse_ata_smart(&unknown).unwrap();
        assert_eq!(ata_health(&unknown), DriveHealthState::Unknown);
        assert!(parse_ata_smart(&[0u8; 512]).is_none());
    }

    #[test]
    fn permission_unsupported_and_error_are_distinct() {
        assert_eq!(
            status_for_errno(libc::EACCES),
            DriveStatus::PermissionDenied
        );
        assert_eq!(status_for_errno(libc::EPERM), DriveStatus::PermissionDenied);
        assert_eq!(status_for_errno(libc::ENOTTY), DriveStatus::Unsupported);
        assert_eq!(status_for_errno(libc::EINVAL), DriveStatus::Unsupported);
        assert_eq!(status_for_errno(libc::EOPNOTSUPP), DriveStatus::Unsupported);
        assert_eq!(status_for_errno(libc::EIO), DriveStatus::Error);
        assert_eq!(status_for_errno(libc::ENOENT), DriveStatus::Error);

        let (status, detail) = ProbeFailure::from_errno("SMART read", libc::EPERM).into_parts();
        assert_eq!(status, DriveStatus::PermissionDenied);
        assert!(detail.contains("permission denied") && detail.contains("1"));
        let (status, detail) = ProbeFailure::from_errno("SMART read", libc::ENOTTY).into_parts();
        assert_eq!(status, DriveStatus::Unsupported);
        assert!(detail.contains("not supported"));
        let (status, _) = ProbeFailure::from_errno("SMART read", libc::EIO).into_parts();
        assert_eq!(status, DriveStatus::Error);
    }

    #[test]
    fn only_physical_drive_names_are_collected() {
        assert!(is_physical("sda"));
        assert!(is_physical("vda"));
        assert!(is_physical("nvme0n1"));
        assert!(!is_physical("loop0"));
        assert!(!is_physical("dm-0"));
        assert!(!is_physical("sr0"));
        assert!(!is_physical("zram0"));
    }

    #[test]
    fn collecting_a_fixture_sysfs_never_touches_live_devices() {
        let root = tempfile::tempdir().unwrap();
        std::fs::create_dir_all(root.path().join("sda/device")).unwrap();
        std::fs::write(root.path().join("sda/device/model"), "Fixture SSD\n").unwrap();
        std::fs::write(root.path().join("loop0"), "").unwrap();

        let drives = collect_from(root.path(), &root.path().join("no-such-dev"), 1_790_000_000);
        assert_eq!(drives.len(), 1);
        let drive = &drives[0];
        assert_eq!(drive.name, "/dev/sda");
        assert_eq!(drive.kind, DriveKind::Sata);
        assert_eq!(drive.model.as_deref(), Some("Fixture SSD"));
        assert_eq!(drive.status, DriveStatus::Error);
        assert_eq!(drive.health, DriveHealthState::Unknown);
        assert_eq!(drive.observed_at, 1_790_000_000);
        assert!(drive.detail.is_some());
    }
}
