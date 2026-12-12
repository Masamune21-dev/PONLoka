// Lab-only client. Neither the job nor the web UI can provide a network target.
use crate::{Observation, worker};
use reqwest::{Certificate, Identity, blocking::Client, redirect::Policy};
use serde_json::{Value, json};
use snmp2::{Oid, SyncSession, Value as Snmp};
use std::{fs, io::Read, time::Duration};

const BASE: &str = "https://127.0.0.1:19443/internal/agent/v1";
fn endpoint(model: &str) -> Result<u16, &'static str> {
    match model {
        "C300" => Ok(19161),
        "C320" => Ok(19162),
        _ => Err("unknown simulator"),
    }
}

fn observe(model: &str, community: &[u8]) -> Result<Value, &'static str> {
    let addr = std::net::SocketAddr::from(([127, 0, 0, 1], endpoint(model)?));
    let mut s = SyncSession::new_v2c(addr, community, Some(Duration::from_secs(2)), 1)
        .map_err(|_| "SNMP_SOCKET")?;
    let object = Oid::from(&[1, 3, 6, 1, 2, 1, 1, 2, 0]).unwrap();
    let uptime = Oid::from(&[1, 3, 6, 1, 2, 1, 1, 3, 0]).unwrap();
    let name = Oid::from(&[1, 3, 6, 1, 2, 1, 1, 5, 0]).unwrap();
    let mut reply = s
        .get_many(&[&object, &uptime, &name])
        .map_err(|_| "DEVICE_TIMEOUT")?;
    if reply.error_status != 0 {
        return Err("SNMP_ERROR");
    }
    let oid = match reply.varbinds.next() {
        Some((key, Snmp::ObjectIdentifier(v))) if key == object => v.to_string(),
        _ => return Err("OID_UNSUPPORTED"),
    };
    let ticks = match reply.varbinds.next() {
        Some((key, Snmp::Timeticks(v))) if key == uptime => v,
        _ => return Err("INVALID_UPTIME"),
    };
    let expected = format!("LAB-{model}");
    match reply.varbinds.next() {
        Some((key, Snmp::OctetString(v))) if key == name && v == expected.as_bytes() => {}
        _ => return Err("TARGET_CHANGED"),
    };
    if reply.varbinds.next().is_some() {
        return Err("EXCESS_DATA");
    }
    Ok(json!({"sys_name":expected,"sys_object_id":oid,"uptime_ticks":ticks}))
}

fn post(client: &Client, path: &str, payload: &Value) -> Result<Value, &'static str> {
    let response = client
        .post(format!("{BASE}/{path}"))
        .json(payload)
        .send()
        .map_err(|_| "agent connection failed")?;
    if !response.status().is_success() {
        return Err("control plane rejected request");
    }
    let mut body = Vec::new();
    response
        .take(8193)
        .read_to_end(&mut body)
        .map_err(|_| "agent read failed")?;
    if body.len() > 8192 {
        return Err("oversized response");
    }
    serde_json::from_slice(&body).map_err(|_| "invalid response")
}

pub fn run(rows: &[Observation]) -> Result<(), &'static str> {
    let model = std::env::args().nth(2).ok_or("missing simulator")?;
    endpoint(&model)?;
    let pem = fs::read("identity.pem").map_err(|_| "missing certificate")?;
    let ca = fs::read("ca.crt").map_err(|_| "missing CA")?;
    let community = fs::read("community").map_err(|_| "missing lab credential")?;
    let client = Client::builder()
        .use_rustls_tls()
        .tls_built_in_root_certs(false)
        .add_root_certificate(Certificate::from_pem(&ca).map_err(|_| "invalid CA")?)
        .identity(Identity::from_pem(&pem).map_err(|_| "invalid certificate")?)
        .no_proxy()
        .https_only(true)
        .redirect(Policy::none())
        .timeout(Duration::from_secs(10))
        .build()
        .map_err(|_| "agent TLS error")?;
    loop {
        let response = post(
            &client,
            "leases/claim",
            &json!({"schema_version":1,"slots":1,"types":["poll.status"]}),
        )?;
        let jobs = response["data"].as_array().ok_or("invalid job list")?;
        if jobs.len() > 1 {
            return Err("slot overflow");
        }
        if let Some(job) = jobs.first() {
            if job["job"]["model"] != model {
                return Err("scope mismatch");
            }
            let mut result = worker::result(&job.to_string(), rows)?;
            let id = result["lease_id"]
                .as_str()
                .ok_or("invalid lease")?
                .to_owned();
            if id.len() != 36 || !id.bytes().all(|c| c.is_ascii_hexdigit() || c == b'-') {
                return Err("invalid lease");
            }
            match observe(&model, &community) {
                Ok(v) => result["snmp"] = v,
                Err(reason) => {
                    result["rows"] = json!([]);
                    result["coverage"] = json!("failed");
                    result["error_code"] = json!(reason);
                }
            }
            post(&client, &format!("leases/{id}/complete"), &result)?;
            println!("{model} {}", result["coverage"]);
        }
        std::thread::sleep(Duration::from_secs(10));
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn only_fixed_local_profiles() {
        assert_eq!(endpoint("C300"), Ok(19161));
        assert_eq!(endpoint("C320"), Ok(19162));
        assert!(endpoint("127.0.0.1:161").is_err());
        assert!(endpoint("C600").is_err());
    }
}
