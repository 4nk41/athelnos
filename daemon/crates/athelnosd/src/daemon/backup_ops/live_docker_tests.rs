use super::*;
use std::os::unix::fs::PermissionsExt;
use std::process::{Command, Output};

fn docker(args: &[&str]) -> Output {
    Command::new("docker").args(args).output().unwrap()
}

fn checked(args: &[&str]) -> Vec<u8> {
    let out = docker(args);
    assert!(
        out.status.success(),
        "docker {args:?}: {}",
        String::from_utf8_lossy(&out.stderr)
    );
    out.stdout
}

fn exec<'a>(name: &'a str, args: &[&'a str]) -> Vec<&'a str> {
    [vec!["exec", name], args.to_vec()].concat()
}

struct OwnedContainer(String);

impl Drop for OwnedContainer {
    fn drop(&mut self) {
        let _ = docker(&["rm", "-fv", &self.0]);
    }
}

const OBSERVE: &str = r#"
set -eu
state=$(dirname "$0")
mode=$(cat "$state/mode")
engine=$(cat "$state/engine")
if [ "$1" = run ]; then
    [ "$2" = --rm ]
    [ "$3" = --name ]
    [ "$5" = --network ]
    [ "$6" = none ]
    [ "$7" = --pull=never ]
    name=$4
    case "$name" in athelnos-drill-*) ;; *) exit 98 ;; esac
    printf '%s\n' "$name" > "$state/container"
    id=$(docker "$@")
    [ "$(docker inspect --format '{{.HostConfig.AutoRemove}}|{{.HostConfig.NetworkMode}}|{{len .HostConfig.PortBindings}}' "$id")" = 'true|none|0' ]
    [ "$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/drill"}}{{.Type}}|{{.RW}}{{end}}{{end}}' "$id")" = 'bind|false' ]
    docker inspect --format '{{range .Mounts}}{{if eq .Type "volume"}}{{println .Name}}{{end}}{{end}}' "$id" > "$state/volumes"
    printf '%s\n' "$id" > "$state/id"
    touch "$state/inspected"
    printf '%s\n' "$id"
    exit 0
fi
if [ "$1" = exec ]; then
    [ "$2" = "$(cat "$state/container")" ]
    # Hold the first exec open until the independent observer cancels it.
    if [ "$mode" = cancel ]; then exec sleep 30; fi
    case "$engine:$3:$*" in
        postgres:psql:*'select count(*) from pg_database'*)
            value=$(docker exec "$2" psql -U postgres -tAc 'SELECT value FROM drill_fixture') ;;
        mysql:mysql:*'show databases'*)
            value=$(docker exec "$2" mysql -uroot -Nse 'SELECT value FROM drill_db.drill_fixture') ;;
        redis:redis-cli:*' dbsize')
            value=$(docker exec "$2" redis-cli --raw GET drill_fixture) ;;
        *) exec docker "$@" ;;
    esac
    [ "$value" = snapshot ]
    touch "$state/replayed"
    if [ "$mode" = failure ]; then
        code=0
        docker exec "$2" false || code=$?
        [ "$code" -eq 1 ]
        touch "$state/forced-failure"
        exit 1
    fi
fi
exec docker "$@"
"#;

#[tokio::test]
#[ignore = "requires preloaded Docker images and a disposable CI Docker daemon"]
async fn live_docker_restore_drill() {
    let engine = std::env::var("ATHELNOS_DRILL_ENGINE").expect("set the CI matrix engine");
    let (image, file, strategy, env) = match engine.as_str() {
        "postgres" => (
            "postgres:16-alpine",
            "postgres.sql",
            Strategy::Postgres {
                user: "postgres".into(),
            },
            Some("POSTGRES_HOST_AUTH_METHOD=trust"),
        ),
        "mysql" => (
            "mysql:8",
            "mysql.sql",
            Strategy::Mysql,
            Some("MYSQL_ALLOW_EMPTY_PASSWORD=yes"),
        ),
        "redis" => (
            "redis:7-alpine",
            "dump.rdb",
            Strategy::Redis {
                data_dir: "/data".into(),
            },
            None,
        ),
        _ => panic!("unknown drill engine: {engine}"),
    };
    let work = tempfile::tempdir().unwrap();
    let source = OwnedContainer(format!(
        "athelnos-ci-source-{}",
        uuid::Uuid::new_v4().simple()
    ));
    let mut run = vec![
        "run",
        "--rm",
        "--network",
        "none",
        "--pull=never",
        "-d",
        "--name",
        &source.0,
    ];
    if let Some(env) = env {
        run.extend(["-e", env]);
    }
    run.push(image);
    let source_id = checked(&run);
    let exec_checked = |args: &[&str]| checked(&exec(&source.0, args));
    let ready = match engine.as_str() {
        "postgres" => vec!["pg_isready", "-h", "127.0.0.1", "-U", "postgres"],
        "mysql" => vec![
            "sh",
            "-c",
            "test \"$(cat /proc/1/comm)\" = mysqld && mysql -uroot -Nse 'SELECT 1'",
        ],
        _ => vec!["redis-cli", "ping"],
    };
    let deadline = Instant::now() + Duration::from_secs(90);
    while !docker(&exec(&source.0, &ready)).status.success() {
        assert!(Instant::now() < deadline, "source {engine} did not start");
        tokio::time::sleep(Duration::from_millis(500)).await;
    }
    let source_state = |value: &str| match engine.as_str() {
        "postgres" => exec_checked(&[
            "psql",
            "-U",
            "postgres",
            "-v",
            "ON_ERROR_STOP=1",
            "-c",
            value,
        ]),
        "mysql" => exec_checked(&["mysql", "-uroot", "-e", value]),
        _ => exec_checked(&["redis-cli", "SET", "drill_fixture", value]),
    };
    source_state(match engine.as_str() {
        "postgres" => "CREATE TABLE drill_fixture (value text); INSERT INTO drill_fixture VALUES ('snapshot')",
        "mysql" => "CREATE DATABASE drill_db; CREATE TABLE drill_db.drill_fixture (value varchar(20)); INSERT INTO drill_db.drill_fixture VALUES ('snapshot')",
        _ => "snapshot",
    });
    let dump = match engine.as_str() {
        "postgres" => exec_checked(&[
            "pg_dump",
            "-U",
            "postgres",
            "-d",
            "postgres",
            "-t",
            "drill_fixture",
        ]),
        "mysql" => exec_checked(&[
            "mysqldump",
            "-uroot",
            "--single-transaction",
            "--databases",
            "drill_db",
        ]),
        _ => {
            assert_eq!(exec_checked(&["redis-cli", "SAVE"]), b"OK\n");
            exec_checked(&["cat", "/data/dump.rdb"])
        }
    };
    source_state(match engine.as_str() {
        "postgres" => "UPDATE drill_fixture SET value = 'live'",
        "mysql" => "UPDATE drill_db.drill_fixture SET value = 'live'",
        _ => "live",
    });
    let read_source: &[&str] = match engine.as_str() {
        "postgres" => &[
            "psql",
            "-U",
            "postgres",
            "-tAc",
            "SELECT value FROM drill_fixture",
        ],
        "mysql" => &[
            "mysql",
            "-uroot",
            "-Nse",
            "SELECT value FROM drill_db.drill_fixture",
        ],
        _ => &["redis-cli", "--raw", "GET", "drill_fixture"],
    };

    let snapshotter = Snapshotter::new(
        work.path().join("backups"),
        100,
        daemon_backup::DEFAULT_RETENTION,
    );
    let service = postgres_service(); // drill_with uses its name to find the fixture.
    let id = "1760000000-manual";
    let dir = snapshotter.service_dir(&service.name).join(id);
    std::fs::create_dir_all(&dir).unwrap();
    std::fs::set_permissions(&dir, std::fs::Permissions::from_mode(0o700)).unwrap();
    let payload = dir.join(file);
    std::fs::write(&payload, dump).unwrap();
    std::fs::set_permissions(&payload, std::fs::Permissions::from_mode(0o600)).unwrap();
    let (bytes, sha256) = daemon_backup::sha256_file(&payload).await.unwrap();
    daemon_backup::write_manifest(
        &dir,
        &Manifest {
            service: service.name.clone(),
            id: id.into(),
            created_at: 1_760_000_000,
            reason: "manual".into(),
            strategy: strategy_name(&strategy).into(),
            files: vec![daemon_backup::snapshot::ManifestFile {
                name: file.into(),
                bytes,
                sha256,
            }],
            total_bytes: bytes,
            uploaded_to: None,
        },
    )
    .unwrap();
    let saved = tree_state(&dir);

    for mode in ["success", "failure", "cancel"] {
        let observer = work.path().join(mode);
        std::fs::create_dir(&observer).unwrap();
        std::fs::write(observer.join("mode"), mode).unwrap();
        std::fs::write(observer.join("engine"), &engine).unwrap();
        let observed_docker = fake_docker(&observer, OBSERVE);
        let drills = drills_dir(&observer);
        let mut ctx = drill_context();
        let (cancel, receiver) = tokio::sync::watch::channel(false);
        ctx.cancel = receiver;
        let notify = (mode == "cancel").then(|| {
            let inspected = observer.join("inspected");
            tokio::spawn(async move {
                tokio::time::timeout(Duration::from_secs(30), async {
                    while !inspected.exists() {
                        tokio::time::sleep(Duration::from_millis(25)).await;
                    }
                })
                .await
                .expect("live target inspection did not complete before cancellation");
                cancel.send(true).unwrap();
            })
        });
        let report = tokio::time::timeout(
            Duration::from_secs(150),
            drill_with(
                &snapshotter,
                &ctx,
                &service,
                &strategy,
                id,
                observed_docker.to_str().unwrap(),
                &drills,
            ),
        )
        .await;
        // Observe and assert cleanup before using a scoped fallback on test failure.
        let name = std::fs::read_to_string(observer.join("container")).unwrap();
        let target = OwnedContainer(name.trim().into());
        if let Some(notify) = notify {
            notify.await.unwrap();
        }
        assert!(
            observer.join("inspected").exists(),
            "{engine} {mode} did not inspect a live drill"
        );
        let drill_id = std::fs::read_to_string(observer.join("id")).unwrap();
        assert_ne!(drill_id.trim().as_bytes(), source_id.trim_ascii());
        let volumes = std::fs::read_to_string(observer.join("volumes")).unwrap();
        assert!(checked(&["ps", "-aq", "--filter", &format!("id={}", drill_id.trim())]).is_empty());
        for volume in volumes.lines().filter(|name| !name.is_empty()) {
            let filters = checked(&["volume", "ls", "-q", "--filter", &format!("name={volume}")]);
            assert!(!String::from_utf8_lossy(&filters)
                .lines()
                .any(|name| name == volume));
        }
        assert_no_drill_dirs(&drills);
        assert_eq!(exec_checked(read_source), b"live\n");
        assert_eq!(
            checked(&["inspect", "--format", "{{.Id}}", &source.0]),
            source_id
        );
        assert_eq!(tree_state(&dir), saved);
        let report = report.expect("drill exceeded the CI harness deadline");
        match mode {
            "success" => {
                assert_eq!(report.unwrap()["replayed"], true);
                assert!(observer.join("replayed").exists());
            }
            "failure" => {
                assert_eq!(report.unwrap_err().phase, "verify");
                assert!(observer.join("replayed").exists());
                assert!(observer.join("forced-failure").exists());
            }
            _ => assert_eq!(report.unwrap_err().phase, "cancelled"),
        }
        println!("{engine} {mode}: isolated target observed and cleaned; source unchanged");
        drop(target);
    }
}
