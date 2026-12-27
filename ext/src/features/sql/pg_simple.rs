//! Running a Postgres statement through the simple query protocol, so the server
//! answers in its text format.
//!
//! The reason is one line of sqlx: its executor binds every prepared statement
//! with `result_formats: &[PgValueFormat::Binary]` and offers no way to ask for
//! anything else. That is a fine default for an application that names its types
//! at compile time — sqlx decodes the binary form into the `T` it was asked for —
//! but this core has no types to name: the column type arrives in the server's
//! answer and the value leaves for PHP. Reproducing Postgres's text form from the
//! binary one means reimplementing its forty `*_out` functions, which is a lot of
//! code to write in order to get back what the server would have printed anyway.
//!
//! sqlx picks the protocol by whether arguments were passed, so the way to reach
//! the text format is to pass none. The parameters then have to travel some other
//! way, and they travel the way Postgres itself provides:
//!
//! ```sql
//! PREPARE sconcur_7 AS SELECT * FROM t WHERE id = $1;
//! EXECUTE sconcur_7($sc$5$sc$);
//! DEALLOCATE sconcur_7;
//! ```
//!
//! The caller's SQL is never parsed or rewritten — it goes into PREPARE verbatim,
//! so a `$1` inside a string literal of theirs stays a `$1` of theirs. The server
//! infers each parameter's type from where it appears, which is what the PHP
//! side's shapes rest on.
//!
//! Injection safety rests on dollar quoting rather than on escaping. A dollar
//! quoted literal has no escape sequences at all: nothing inside `$tag$…$tag$`
//! can end it except that exact tag, so a value cannot break out whatever it
//! holds — quotes, backslashes, semicolons — as long as the tag is not in the
//! value, which is checked. That property does not depend on
//! `standard_conforming_strings`, which escaping would.

use std::sync::atomic::{AtomicU64, Ordering};

use super::values::Binding;

/// Names have to be unique per connection, and a pool hands the same connection
/// to different callers over time. The counter is process-wide, which is
/// stricter than it needs to be and costs one relaxed increment.
static SEQUENCE: AtomicU64 = AtomicU64::new(0);

/// A statement ready for PostgreSQL's simple query protocol. When `name` is
/// `Some`, the SQL wraps the query in `PREPARE`/`EXECUTE`/`DEALLOCATE` under
/// that session-scoped name; callers must run `DEALLOCATE {name}` on the same
/// connection if `EXECUTE` fails or is cancelled before `DEALLOCATE` runs.
pub struct PreparedStatement {
    pub sql: String,
    pub name: Option<String>,
}

/// The statement to send. Without parameters the caller's SQL travels as it is;
/// with them it is wrapped in the PREPARE/EXECUTE/DEALLOCATE above.
///
/// A newline separates `{trimmed}` from `; EXECUTE` so a trailing single-line
/// `-- comment` in the caller's SQL cannot comment out the EXECUTE/DEALLOCATE.
/// In PostgreSQL `PREPARE` is session-scoped (not rolled back on error), so the
/// caller must deallocate `PreparedStatement::name` on failure or early drop.
pub fn statement(sql: &str, bindings: &[Binding]) -> Result<PreparedStatement, String> {
    let trimmed = sql.trim().trim_end_matches(';');

    if bindings.is_empty() {
        return Ok(PreparedStatement {
            sql: trimmed.to_string(),
            name: None,
        });
    }

    let name = format!("sconcur_{}", SEQUENCE.fetch_add(1, Ordering::Relaxed));

    let arguments = bindings
        .iter()
        .enumerate()
        .map(|(index, binding)| literal(binding, index))
        .collect::<Result<Vec<_>, String>>()?
        .join(", ");

    Ok(PreparedStatement {
        sql: format!(
            "PREPARE {name} AS {trimmed}\n; EXECUTE {name}({arguments}); DEALLOCATE {name};"
        ),
        name: Some(name),
    })
}

/// One binding as a literal EXECUTE will accept.
///
/// Nothing is cast here. A parameter's type is the one PREPARE inferred for its
/// position, and an untyped literal is coerced into it by the server — which is
/// how a PHP string reaches a `numeric`, `date` or `uuid` column. Casting here
/// would break exactly that: `'2026-06-16'::text` is not assignable to a date.
fn literal(binding: &Binding, index: usize) -> Result<String, String> {
    Ok(match binding {
        Binding::Null => "NULL".to_string(),
        Binding::Bool(flag) => match flag {
            true => "TRUE".to_string(),
            false => "FALSE".to_string(),
        },
        Binding::Int(number) => number.to_string(),
        // {:?} rather than {}: it round-trips, where Display can shorten. The
        // non-finite three have no literal form and are cast, since there is no
        // column type they could be coerced into other than a float.
        Binding::Float(number) => match number.is_finite() {
            true => format!("{number:?}"),
            false => format!("'{number}'::float8"),
        },
        // Refused here rather than on the wire. Postgres holds no NUL in a text
        // value at all, and a statement carrying one comes back as "invalid
        // message format", which names neither the parameter nor the reason.
        // A UTF-8 PHP string becomes a text literal whatever the parameter's
        // type, so binding it to a bytea parameter does not help either: the
        // way out is encoding the bytes on the PHP side, and the error says so.
        Binding::Text(text) => match text.contains('\0') {
            true => {
                return Err(format!(
                    "binding {}: a UTF-8 string is sent as text, which cannot hold a NUL byte, \
                     whatever the parameter's type; encode the bytes (for example hex with decode($n, 'hex'))",
                    index + 1,
                ));
            }
            false => dollar_quote(text),
        },
        // Escape-string hex (`E'\\x...'::bytea`) works identically whether
        // `standard_conforming_strings` is on or off, and lifts the NUL limit.
        Binding::Bytes(bytes) => {
            let hex = bytes
                .iter()
                .map(|byte| format!("{byte:02x}"))
                .collect::<String>();

            format!("E'\\\\x{hex}'::bytea")
        }
    })
}

/// Wraps a value in a dollar quoted literal, choosing a tag `$sc...$` strictly
/// longer than any `$sc+$` (or trailing `$sc+` that would abut the closing `$`)
/// present in `text` in a single O(N) pass.
fn dollar_quote(text: &str) -> String {
    let bytes = text.as_bytes();
    let mut max_c_run: usize = 0;
    let mut index: usize = 0;

    while index + 2 < bytes.len() {
        if bytes[index] == b'$' && bytes[index + 1] == b's' && bytes[index + 2] == b'c' {
            let mut run = 1;
            let mut cursor = index + 3;

            while cursor < bytes.len() && bytes[cursor] == b'c' {
                run += 1;
                cursor += 1;
            }

            if cursor == bytes.len() || bytes[cursor] == b'$' {
                if run > max_c_run {
                    max_c_run = run;
                }
            }

            index = cursor;

            continue;
        }

        index += 1;
    }

    let c_count = max_c_run + 1;
    let mut tag = String::with_capacity(1 + c_count);
    tag.push('s');

    for _ in 0..c_count {
        tag.push('c');
    }

    format!("${tag}${text}${tag}$")
}

#[cfg(test)]
mod tests {
    use super::*;

    fn rendered(binding: &Binding) -> String {
        literal(binding, 0).unwrap()
    }

    #[test]
    fn a_statement_without_bindings_travels_unwrapped() {
        let plain = statement("SELECT 1", &[]).unwrap();
        assert_eq!(plain.sql, "SELECT 1");
        assert!(plain.name.is_none());

        let trimmed = statement("  SELECT 1;  ", &[]).unwrap();
        assert_eq!(trimmed.sql, "SELECT 1");
        assert!(trimmed.name.is_none());
    }

    /// The caller's SQL is not parsed, so a `$1` of theirs inside a string stays
    /// theirs — the reason this wraps the statement rather than substituting
    /// placeholders into it.
    fn wrapped(sql: &str, bindings: &[Binding]) -> String {
        let prepared = statement(sql, bindings).unwrap();
        let start = prepared.sql.find(" AS ").unwrap() + 4;
        let end = prepared.sql.find("\n; EXECUTE ").unwrap();

        prepared.sql[start..end].to_string()
    }

    #[test]
    fn the_callers_sql_is_passed_through_untouched() {
        let sql = "SELECT 'costs $1 dollars' AS note, $1::int AS value";

        assert_eq!(wrapped(sql, &[Binding::Int(4)]), sql);
    }

    #[test]
    fn a_trailing_line_comment_does_not_swallow_execute() {
        let sql = "SELECT $1::int -- trailing comment";
        let prepared = statement(sql, &[Binding::Int(7)]).unwrap();

        assert!(prepared.name.is_some());
        assert!(prepared.sql.contains("-- trailing comment\n; EXECUTE "));
    }

    /// Nothing a value can hold ends a dollar quoted literal, and a value that
    /// holds the tag gets a longer one.
    #[test]
    fn a_value_cannot_break_out_of_its_literal() {
        assert_eq!(rendered(&Binding::Text("plain".into())), "$sc$plain$sc$");
        assert_eq!(
            rendered(&Binding::Text("'; DROP TABLE t; --".into())),
            "$sc$'; DROP TABLE t; --$sc$"
        );
        assert_eq!(rendered(&Binding::Text("a\\b".into())), "$sc$a\\b$sc$");
        assert_eq!(rendered(&Binding::Text("$sc$".into())), "$scc$$sc$$scc$");
        assert_eq!(
            rendered(&Binding::Text("$sc$ $scc$".into())),
            "$sccc$$sc$ $scc$$sccc$"
        );
        assert_eq!(
            rendered(&Binding::Text("$sc$$scc$".into())),
            "$sccc$$sc$$scc$$sccc$"
        );
        // Trailing $sc+ without a closing $ would abut the closing delimiter's $.
        assert_eq!(rendered(&Binding::Text("$sc".into())), "$scc$$sc$scc$");
        assert_eq!(
            rendered(&Binding::Text("hello$sc".into())),
            "$scc$hello$sc$scc$"
        );
        assert_eq!(
            rendered(&Binding::Text("$sc$$scc".into())),
            "$sccc$$sc$$scc$sccc$"
        );
        assert_eq!(
            rendered(&Binding::Text("$sc$sc".into())),
            "$scc$$sc$sc$scc$"
        );

        for sample in ["$", "$s", "$sc", "foo$sc", "$sc$$scc", "$sc$sc", "$sccc"] {
            let quoted = dollar_quote(sample);
            let close_pos = quoted[1..].find('$').unwrap() + 1;
            let delimiter = &quoted[..=close_pos];
            assert!(quoted.ends_with(delimiter), "{quoted}");
            assert_eq!(
                quoted[delimiter.len()..].find(delimiter),
                Some(sample.len()),
                "premature closing delimiter for {sample:?}: {quoted}"
            );
        }

        // A NUL is refused with a message, not sent for the server to reject
        // with "invalid message format".
        assert!(literal(&Binding::Text("a\0b".into()), 0).is_err());
    }

    #[test]
    fn the_scalar_literals_are_what_postgres_reads_back() {
        assert_eq!(rendered(&Binding::Null), "NULL");
        assert_eq!(rendered(&Binding::Bool(true)), "TRUE");
        assert_eq!(rendered(&Binding::Bool(false)), "FALSE");
        assert_eq!(rendered(&Binding::Int(-7)), "-7");
        assert_eq!(rendered(&Binding::Float(1.5)), "1.5");
        assert_eq!(rendered(&Binding::Float(f64::NAN)), "'NaN'::float8");

        // bytea takes the NUL a text value cannot, and E'\\x...' is safe regardless
        // of standard_conforming_strings.
        assert_eq!(
            rendered(&Binding::Bytes(vec![0x00, 0x01, 0xff])),
            "E'\\\\x0001ff'::bytea"
        );
    }
}
