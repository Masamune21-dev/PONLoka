// The local lab exchanges one JSON line per lease over private process pipes.
// No network transport or device credentials are supported by this worker.
use crate::Observation;
use serde::Deserialize;
use serde_json::{Value, json};
use std::io::{self, BufRead, Read, Write};

#[derive(Deserialize)]
struct Lease {
    schema_version: u8,
    lease_id: String,
    attempt_id: String,
    fence: u64,
    job: Job,
}
#[derive(Deserialize)]
struct Job {
    id: String,
    #[serde(rename = "type")]
    kind: String,
    olt_id: String,
    model: String,
}
pub(crate) fn result(input: &str, rows: &[Observation]) -> Result<Value, &'static str> {
    let lease: Lease = serde_json::from_str(input).map_err(|_| "invalid lease")?;
    if lease.schema_version != 1
        || lease.job.kind != "poll.status"
        || lease.fence == 0
        || lease.job.olt_id.is_empty()
        || lease.job.id.is_empty()
        || lease.attempt_id.is_empty()
        || lease.lease_id.is_empty()
    {
        return Err("unsupported lease");
    }
    let observations: Vec<_> = rows.iter().filter(|r| r.model == lease.job.model).collect();
    if observations.is_empty() {
        return Err("driver mismatch");
    }
    Ok(json!({
        "schema_version":1,"lease_id":lease.lease_id,"attempt_id":lease.attempt_id,
        "fence":lease.fence,"job_id":lease.job.id,"olt_id":lease.job.olt_id,
        "seq":1,"coverage":"complete","rows":observations
    }))
}

pub fn run(rows: &[Observation]) -> Result<(), &'static str> {
    let mut input = io::stdin().lock();
    let mut output = io::stdout().lock();
    loop {
        let mut line = String::new();
        let len = input
            .by_ref()
            .take(4097)
            .read_line(&mut line)
            .map_err(|_| "input error")?;
        if len == 0 {
            return Ok(());
        }
        if len > 4096 || !line.ends_with('\n') {
            return Err("invalid frame");
        }
        let message = result(&line, rows)?;
        writeln!(output, "{message}")
            .and_then(|_| output.flush())
            .map_err(|_| "output error")?;
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn accepts_only_scoped_read_jobs() {
        let rows = crate::decode(include_str!("../fixtures/zte.json")).unwrap();
        let mut request = json!({"schema_version":1,"lease_id":"lease","attempt_id":"try","fence":2,
            "job":{"type":"poll.status","model":"C320","id":"job","olt_id":"olt"}});
        let response = result(&request.to_string(), &rows).unwrap();
        assert_eq!(response["fence"], 2);
        let filtered = response["rows"].as_array().unwrap();
        assert_eq!(filtered.len(), 8);
        assert!(filtered.iter().all(|r| r["model"] == "C320"));
        request["job"]["model"] = json!("C600");
        assert!(result(&request.to_string(), &rows).is_err());
        request["job"]["model"] = json!("C300");
        request["job"]["type"] = json!("onu.reboot");
        assert!(result(&request.to_string(), &rows).is_err());
    }
}
