//! `database_query`: a query against a database the machine runs itself
//! (PostgreSQL, MySQL or MariaDB from the distribution, as a systemd unit),
//! for the panel's Database tab. Containers go through `service_exec`.
//!
//! The panel only sends the query. The commands are fixed here, and the
//! query, database name and nonce reach them as settings, never as shell
//! text. PostgreSQL runs as the service's own user, so it signs in the way
//! the distribution sets it up (peer authentication); MySQL and MariaDB run
//! as root over the local socket, or with root's `~/.my.cnf`.
//!
//! The output is printed the way the panel's container commands print it:
//! sections marked with the nonce, and the client's output as unpadded
//! base64, so the log stays plain ASCII lines and the daemon's redaction has
//! nothing in it to change.

use std::fs;
use std::path::Path;
use std::time::Duration;

use daemon_backup::Strategy;
use daemon_jobs::{run_child, ChildOutcome, Failure, JobContext};
use daemon_services::{ManagedService, RunBy};
use serde_json::{json, Value};

pub const MAX_SQL: usize = 20_000;

const MAX_DATABASE: usize = 128;

/// The client stops at 55s and the statement at 50s, before this.
const TIMEOUT: Duration = Duration::from_secs(60);

#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Engine {
    Postgres,
    Mysql,
}

impl Engine {
    fn name(self) -> &'static str {
        match self {
            Engine::Postgres => "postgres",
            Engine::Mysql => "mysql",
        }
    }
}

#[derive(Debug)]
pub struct Query<'a> {
    pub engine: &'a str,
    pub database: Option<&'a str>,
    pub sql: &'a str,
    pub read_only: bool,
    pub count: bool,
    pub nonce: &'a str,
}

/// Which client a service takes, and for PostgreSQL the user it runs as:
/// the same services the daemon backs up with pg_dumpall or mysqldump.
pub fn engine_of(service: &ManagedService) -> Option<(Engine, Option<String>)> {
    if !matches!(service.run_by, RunBy::Systemd { .. }) {
        return None;
    }

    match Strategy::for_service(service)? {
        Strategy::Postgres { user } => Some((Engine::Postgres, Some(user))),
        Strategy::Mysql => Some((Engine::Mysql, None)),
        _ => None,
    }
}

/// Everything the panel sent, checked before anything runs.
pub fn check(engine: Engine, query: &Query) -> Result<(), Failure> {
    let refuse = |why: &str| Failure::new("database", why.to_string());

    if query.engine != engine.name() {
        return Err(refuse(&format!(
            "this service is a {} database, not {}",
            engine.name(),
            query.engine
        )));
    }

    if query.nonce.len() != 32
        || !query
            .nonce
            .bytes()
            .all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
    {
        return Err(refuse("the nonce must be 32 lowercase hex characters"));
    }

    if query.sql.trim().is_empty() {
        return Err(refuse("there's no query to run"));
    }
    if query.sql.len() > MAX_SQL {
        return Err(refuse(&format!("the query is over {MAX_SQL} bytes")));
    }
    if query.sql.contains('\0') {
        return Err(refuse("the query has a NUL byte in it"));
    }
    // psql runs a -c string that starts with a backslash as its own command,
    // and \! runs a shell.
    if engine == Engine::Postgres && query.sql.trim_start().starts_with('\\') {
        return Err(refuse("backslash commands aren't run here, only SQL"));
    }
    if query.read_only && transaction_control(engine, query.sql) {
        return Err(refuse(
            "transaction control statements aren't allowed in a read-only query",
        ));
    }

    if let Some(database) = query.database {
        let lower = database.to_ascii_lowercase();
        if database.len() > MAX_DATABASE
            || database.chars().any(char::is_control)
            // A connection string would send the client somewhere else.
            || database.contains('=')
            || lower.starts_with("postgres://")
            || lower.starts_with("postgresql://")
        {
            return Err(refuse("give the database's name only"));
        }
    }

    Ok(())
}

/// Transaction-control statements can end the read-only transaction and open
/// a writable one, so refuse them before the client sees the query. Strings,
/// quoted identifiers and (except MySQL executable comments) comments are
/// ignored so ordinary text containing keywords still passes.
fn transaction_control(engine: Engine, sql: &str) -> bool {
    let bytes = sql.as_bytes();
    let mut i = 0;
    let mut words: Vec<String> = Vec::new();

    while i < bytes.len() {
        let b = bytes[i];
        match b {
            b'\'' | b'"' | b'`' => {
                let quote = b;
                i += 1;
                while i < bytes.len() {
                    if engine == Engine::Mysql && quote != b'`' && bytes[i] == b'\\' {
                        i += 2;
                        continue;
                    }
                    if bytes[i] == quote {
                        if i + 1 < bytes.len() && bytes[i + 1] == quote {
                            i += 2;
                            continue;
                        }
                        i += 1;
                        break;
                    }
                    i += 1;
                }
            }
            b'-' if i + 1 < bytes.len()
                && bytes[i + 1] == b'-'
                && (engine == Engine::Postgres
                    || bytes
                        .get(i + 2)
                        .is_none_or(|b| b.is_ascii_whitespace() || b.is_ascii_control())) =>
            {
                while i < bytes.len() && bytes[i] != b'\n' {
                    i += 1;
                }
            }
            b'#' if engine == Engine::Mysql => {
                while i < bytes.len() && bytes[i] != b'\n' {
                    i += 1;
                }
            }
            b'/' if i + 1 < bytes.len() && bytes[i + 1] == b'*' => {
                if engine == Engine::Mysql && bytes.get(i + 2) == Some(&b'!') {
                    i += 3;
                    while i < bytes.len() && bytes[i].is_ascii_digit() {
                        i += 1;
                    }
                } else {
                    i += 2;
                    while i + 1 < bytes.len() && !(bytes[i] == b'*' && bytes[i + 1] == b'/') {
                        i += 1;
                    }
                    i = (i + 2).min(bytes.len());
                }
            }
            b'$' if engine == Engine::Postgres => {
                if let Some(next) = skip_dollar_quote(bytes, i) {
                    i = next;
                } else {
                    i += 1;
                }
            }
            b';' => {
                if ends_transaction_control(&words) {
                    return true;
                }
                words.clear();
                i += 1;
            }
            _ if b.is_ascii_alphanumeric() || b == b'_' => {
                let start = i;
                while i < bytes.len() && (bytes[i].is_ascii_alphanumeric() || bytes[i] == b'_') {
                    i += 1;
                }
                words.push(String::from_utf8_lossy(&bytes[start..i]).to_ascii_uppercase());
            }
            _ => i += 1,
        }
    }

    ends_transaction_control(&words)
}

fn ends_transaction_control(words: &[String]) -> bool {
    let Some(first) = words.first().map(String::as_str) else {
        return false;
    };

    match first {
        "BEGIN" | "START" | "COMMIT" | "END" | "ROLLBACK" | "ABORT" | "SAVEPOINT" | "RELEASE"
        | "LOCK" | "UNLOCK" | "XA" => true,
        "PREPARE" => words.get(1).is_some_and(|w| w == "TRANSACTION"),
        "SET" => words.iter().skip(1).take(4).any(|w| {
            w.starts_with("TRANSACTION") || w.starts_with("AUTOCOMMIT") || w == "CHARACTERISTICS"
        }),
        _ => false,
    }
}

fn skip_dollar_quote(bytes: &[u8], start: usize) -> Option<usize> {
    let mut end = start + 1;
    while end < bytes.len() && (bytes[end].is_ascii_alphanumeric() || bytes[end] == b'_') {
        end += 1;
    }
    if bytes.get(end) != Some(&b'$') {
        return None;
    }

    let tag = &bytes[start..=end];
    let mut i = end + 1;
    while i + tag.len() <= bytes.len() {
        if &bytes[i..i + tag.len()] == tag {
            return Some(i + tag.len());
        }
        i += 1;
    }
    Some(bytes.len())
}

pub async fn query(
    ctx: &JobContext,
    service: &ManagedService,
    query: &Query<'_>,
) -> Result<Value, Failure> {
    let (engine, user) = engine_of(service).ok_or_else(|| {
        Failure::new(
            "database",
            format!(
                "{} isn't a PostgreSQL, MySQL or MariaDB database this machine runs itself",
                service.name
            ),
        )
    })?;
    check(engine, query)?;

    let (script, sql, run_as, home) = match engine {
        Engine::Postgres => {
            let user = user.unwrap_or_else(|| "postgres".into());
            let ids = daemon_files::lookup_user(&user).ok_or_else(|| {
                Failure::new(
                    "database",
                    format!("there's no {user} user on this machine"),
                )
            })?;
            (
                POSTGRES,
                query.sql.to_string(),
                Some(ids),
                home_of(&user).unwrap_or_else(|| "/tmp".into()),
            )
        }
        Engine::Mysql => (
            MYSQL,
            mysql_sql(query),
            None,
            home_of("root").unwrap_or_else(|| "/root".into()),
        ),
    };

    let flag = |on: bool| if on { "1" } else { "" };
    let env = [
        ("SOS_SQL", sql.as_str()),
        ("SOS_DB", query.database.unwrap_or("")),
        ("SOS_NONCE", query.nonce),
        ("SOS_RO", flag(query.read_only)),
        ("SOS_COUNT", flag(query.count)),
        ("HOME", home.as_str()),
    ];
    let script = format!("{script}\n{PRINT}");
    let mut cancel = ctx.cancel.clone();

    match run_child(
        "sh",
        &["-c", &script],
        Some(Path::new("/")),
        &env,
        TIMEOUT,
        &mut cancel,
        &ctx.progress,
        run_as,
    )
    .await
    {
        ChildOutcome::Exited { code, .. } => Ok(json!({ "exit_code": code })),
        ChildOutcome::TimedOut { .. } => Err(Failure::new(
            "database",
            format!("the query was still running after {}s", TIMEOUT.as_secs()),
        )),
        ChildOutcome::Cancelled { .. } => Err(Failure::new("cancelled", "query cancelled")),
        ChildOutcome::Unstartable(e) => Err(Failure::new("database", e)),
    }
}

/// The query as the mysql client gets it: read-only first when asked, and
/// the changed-rows line after it, marked with the nonce (checked as hex).
fn mysql_sql(query: &Query) -> String {
    let mut sql = String::new();
    if query.read_only {
        sql.push_str("START TRANSACTION READ ONLY; ");
        sql.push_str(query.sql.trim_end().trim_end_matches(';'));
    } else {
        sql.push_str(query.sql);
    }
    if query.count {
        let nonce = query.nonce;
        sql.push_str(&format!(
            "\n;SELECT CONCAT('{nonce} ', ROW_COUNT()) AS `{nonce}`"
        ));
    }
    if query.read_only {
        sql.push_str("\nCOMMIT;");
    }
    sql
}

fn home_of(user: &str) -> Option<String> {
    let text = fs::read_to_string("/etc/passwd").ok()?;
    text.lines().find_map(|line| {
        let parts: Vec<&str> = line.split(':').collect();
        (parts.first() == Some(&user) && parts.len() > 5 && !parts[5].is_empty())
            .then(|| parts[5].to_string())
    })
}

const POSTGRES: &str = r#"O=$(mktemp) E=$(mktemp)
trap 'rm -f "$O" "$E"' EXIT
T=; command -v timeout >/dev/null 2>&1 && T="timeout 55"
D="${SOS_DB:-postgres}"
export PGCLIENTENCODING=UTF8 PGOPTIONS="-c statement_timeout=50s${SOS_RO:+ -c default_transaction_read_only=on}"
if [ -n "$SOS_RO" ]; then
    if [ -n "$SOS_COUNT" ]; then
        $T psql -X -q -v ON_ERROR_STOP=1 --csv -P null=NULL -d "$D" --single-transaction -c "SET TRANSACTION READ ONLY" -c "$SOS_SQL" -c "\\echo $SOS_NONCE :ROW_COUNT" > "$O" 2> "$E"
    else
        $T psql -X -q -v ON_ERROR_STOP=1 --csv -P null=NULL -d "$D" --single-transaction -c "SET TRANSACTION READ ONLY" -c "$SOS_SQL" > "$O" 2> "$E"
    fi
elif [ -n "$SOS_COUNT" ]; then
    $T psql -X -q -v ON_ERROR_STOP=1 --csv -P null=NULL -d "$D" -c "$SOS_SQL" -c "\\echo $SOS_NONCE :ROW_COUNT" > "$O" 2> "$E"
else
    $T psql -X -q -v ON_ERROR_STOP=1 --csv -P null=NULL -d "$D" -c "$SOS_SQL" > "$O" 2> "$E"
fi
code=$?"#;

// --binary-mode turns off the client's own commands (system, \!), which
// would otherwise run a shell as root. A client without it isn't used.
const MYSQL: &str = r#"O=$(mktemp) E=$(mktemp)
trap 'rm -f "$O" "$E"' EXIT
T=; command -v timeout >/dev/null 2>&1 && T="timeout 55"
C=mysql; command -v mariadb >/dev/null 2>&1 && C=mariadb
D="$SOS_DB"
if ! $C --help 2>/dev/null | grep -q -- '--binary-mode'; then
    echo "This $C client is too old to run queries from the panel safely. Update it, then try again." > "$E"
    code=2
else
    L="SET SESSION max_execution_time=50000;"
    $C --version 2>/dev/null | grep -qi mariadb && L="SET SESSION max_statement_time=50;"
    $T $C --batch --unbuffered --binary-mode --default-character-set=utf8mb4 ${D:+-D "$D"} -e "SELECT CONNECTION_ID() AS id;$L$SOS_SQL" > "$O" 2> "$E"
    code=$?
    I=$(sed -n 2p "$O"); sed -i 1,2d "$O"
    case "$I" in *[!0-9]*|'') ;; *) [ "$code" = 124 ] && $C -e "KILL $I" >/dev/null 2>&1 ;; esac
fi"#;

const PRINT: &str = r#"echo "$SOS_NONCE database $D"
echo "$SOS_NONCE result"
head -c 160000 "$O" | head -n 400 | base64 | tr -d '=\n' | fold -w 3000
echo
echo "$SOS_NONCE error"
head -c 4000 "$E" | base64 | tr -d '=\n' | fold -w 3000
echo
echo "$SOS_NONCE end $code $(wc -c < "$O") $(wc -l < "$O")""#;

#[cfg(test)]
mod tests {
    use super::*;

    fn query<'a>(sql: &'a str) -> Query<'a> {
        Query {
            engine: "postgres",
            database: None,
            sql,
            read_only: true,
            count: false,
            nonce: "0123456789abcdef0123456789abcdef",
        }
    }

    #[test]
    fn a_plain_query_passes() {
        assert!(check(Engine::Postgres, &query("SELECT 1")).is_ok());
        let named = Query {
            database: Some("shop"),
            ..query("SELECT 1")
        };
        assert!(check(Engine::Postgres, &named).is_ok());
    }

    #[test]
    fn backslash_commands_are_refused_for_psql() {
        assert!(check(Engine::Postgres, &query("\\! id")).is_err());
        assert!(check(Engine::Postgres, &query("  \\! id")).is_err());
        assert!(check(Engine::Postgres, &query("SELECT '\\'")).is_ok());
    }

    #[test]
    fn the_engine_must_match_the_service() {
        assert!(check(Engine::Mysql, &query("SELECT 1")).is_err());
        let mysql = Query {
            engine: "mysql",
            ..query("SELECT 1")
        };
        assert!(check(Engine::Mysql, &mysql).is_ok());
    }

    #[test]
    fn the_nonce_is_hex_only() {
        for nonce in [
            "",
            "0123",
            "0123456789ABCDEF0123456789ABCDEF",
            "0123456789abcdef0123456789abcde'",
        ] {
            let q = Query {
                nonce,
                ..query("SELECT 1")
            };
            assert!(check(Engine::Postgres, &q).is_err(), "{nonce}");
        }
    }

    #[test]
    fn connection_strings_are_refused_as_database_names() {
        for database in [
            "host=elsewhere user=x",
            "postgres://elsewhere/db",
            "PostgreSQL://elsewhere/db",
            "shop\nother",
        ] {
            let q = Query {
                database: Some(database),
                ..query("SELECT 1")
            };
            assert!(check(Engine::Postgres, &q).is_err(), "{database}");
        }
    }

    #[test]
    fn empty_long_and_nul_queries_are_refused() {
        assert!(check(Engine::Postgres, &query("   ")).is_err());
        assert!(check(Engine::Postgres, &query("SELECT 1\0")).is_err());
        let long = "x".repeat(MAX_SQL + 1);
        assert!(check(Engine::Postgres, &query(&long)).is_err());
    }

    #[test]
    fn read_only_queries_refuse_transaction_control() {
        let postgres = [
            "SELECT 1; START TRANSACTION READ WRITE; UPDATE t SET a = 1",
            "BEGIN; UPDATE t SET a = 1",
            "COMMIT; UPDATE t SET a = 1",
            "SET TRANSACTION READ WRITE; UPDATE t SET a = 1",
            "SET SESSION CHARACTERISTICS AS TRANSACTION READ WRITE",
            "SELECT 1; /* comment */ ROLLBACK",
            "SELECT 1; SAVEPOINT s",
            "SELECT 1; RELEASE SAVEPOINT s",
        ];
        for sql in postgres {
            assert!(check(Engine::Postgres, &query(sql)).is_err(), "{sql}");
        }

        let mysql = [
            "START TRANSACTION READ WRITE; UPDATE t SET a = 1",
            "SET SESSION TRANSACTION READ WRITE; UPDATE t SET a = 1",
            "SET SESSION transaction_read_only = 0; UPDATE t SET a = 1",
            "SET autocommit = 0; UPDATE t SET a = 1",
            "SELECT 1; # comment\nBEGIN; UPDATE t SET a = 1",
            "SELECT 1; LOCK TABLES t WRITE",
            "SELECT 1; /*!50000 START TRANSACTION READ WRITE */ UPDATE t SET a = 1",
        ];
        for sql in mysql {
            let q = Query {
                engine: "mysql",
                ..query(sql)
            };
            assert!(check(Engine::Mysql, &q).is_err(), "{sql}");
        }
    }

    #[test]
    fn read_only_allows_keywords_in_literals_and_comments() {
        for sql in [
            "SELECT 'BEGIN' AS x, \"START TRANSACTION\" AS y",
            "SELECT $$BEGIN; COMMIT;$$ AS x",
            "SELECT 1 -- BEGIN\n; SELECT 2",
            "SELECT 1; /* COMMIT */ SELECT 2",
            "SELECT 1; SET application_name = 'ok'",
        ] {
            assert!(check(Engine::Postgres, &query(sql)).is_ok(), "{sql}");
        }
        let write = Query {
            read_only: false,
            ..query("START TRANSACTION READ WRITE; UPDATE t SET a = 1")
        };
        assert!(check(Engine::Postgres, &write).is_ok());
    }

    #[test]
    fn mysql_gets_read_only_and_the_changed_rows_line() {
        let q = Query {
            engine: "mysql",
            count: true,
            ..query("SELECT 1")
        };
        assert_eq!(
            mysql_sql(&q),
            "START TRANSACTION READ ONLY; SELECT 1\n;SELECT CONCAT('0123456789abcdef0123456789abcdef ', ROW_COUNT()) AS `0123456789abcdef0123456789abcdef`\nCOMMIT;"
        );
        let plain = Query {
            engine: "mysql",
            count: false,
            ..query("SELECT 1;")
        };
        assert_eq!(
            mysql_sql(&plain),
            "START TRANSACTION READ ONLY; SELECT 1\nCOMMIT;"
        );
        let write = Query {
            engine: "mysql",
            read_only: false,
            count: false,
            ..q
        };
        assert_eq!(mysql_sql(&write), "SELECT 1");
    }
}
