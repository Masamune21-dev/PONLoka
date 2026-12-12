mod lab_agent;
mod worker;
// Adapted from BMKV's MIT-licensed kv-snmp-poller at fe34255.
// Replay only. Prefix is the ONU-table index, never the IF-MIB port index.
use serde::{Deserialize, Serialize};
use std::collections::HashSet;

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Raw {
    model: String,
    serial: String,
    prefix: u32,
    index: u16,
    phase: i32,
    rx: i32,
}

#[derive(Serialize, Debug)]
struct Observation {
    model: String,
    serial: String,
    slot: u8,
    port: u8,
    index: u16,
    oper: &'static str,
    rx: Option<f64>,
}

fn optical(raw: i32) -> Option<f64> {
    match raw {
        -32768 => None,
        -50000..=-3000 => Some(f64::from(raw) / 1000.0),
        -500..=-5 => Some(f64::from(raw) / 10.0),
        1..=65534 => {
            let milli = i32::from(raw as i16) * 2 - 30000;
            (-45000..=0)
                .contains(&milli)
                .then_some(f64::from(milli) / 1000.0)
        }
        _ => None,
    }
}

fn decode(input: &str) -> Result<Vec<Observation>, &'static str> {
    let rows: Vec<Raw> = serde_json::from_str(input).map_err(|_| "invalid fixture")?;
    let mut serials = HashSet::new();
    let mut addresses = HashSet::new();
    rows.into_iter()
        .map(|r| {
            let [family, slot, port, suffix] = r.prefix.to_be_bytes();
            if !matches!(r.model.as_str(), "C300" | "C320")
                || family != 16
                || suffix != 0
                || slot == 0
                || port == 0
                || r.index == 0
                || r.serial.len() != 12
                || !r
                    .serial
                    .bytes()
                    .all(|c| c.is_ascii_uppercase() || c.is_ascii_digit())
            {
                return Err("invalid identity or unsupported address");
            }
            if !serials.insert(r.serial.clone())
                || !addresses.insert((r.model.clone(), r.prefix, r.index))
            {
                return Err("ambiguous binding");
            }
            let oper = match r.phase {
                1 => "los",
                3 => "online",
                4 => "dying_gasp",
                6 => "offline",
                0 | 2 | 5 => "other",
                _ => "unknown",
            };
            Ok(Observation {
                model: r.model,
                serial: r.serial,
                slot,
                port,
                index: r.index,
                oper,
                rx: optical(r.rx),
            })
        })
        .collect()
}

fn main() -> Result<(), &'static str> {
    let rows = decode(include_str!("../fixtures/zte.json"))?;
    match std::env::args().nth(1).as_deref() {
        Some("--worker") => return worker::run(&rows),
        Some("--lab-agent") => return lab_agent::run(&rows),
        Some(_) => return Err("unsupported mode"),
        None => {}
    }
    println!(
        "{}",
        serde_json::to_string(&rows).map_err(|_| "output error")?
    );
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn signed_optics_and_sentinels() {
        assert_eq!(optical(64032), Some(-33.008));
        for raw in [0, 65535, -32768, i32::MAX, 32768] {
            assert_eq!(optical(raw), None);
        }
    }
    #[test]
    fn index_collision() {
        let rows = decode(include_str!("../fixtures/zte.json")).unwrap();
        assert_eq!((rows[0].slot, rows[0].port), (1, 1));
    }
    #[test]
    fn reject_conflicts_and_unrecognized_models() {
        let data = include_str!("../fixtures/zte.json");
        assert!(decode(&data.replace("C320", "C600")).is_err());
        assert!(decode(&data.replace("ZTEG00000002", "ZTEG00000001")).is_err());
        assert!(decode(&data.replace("\"index\": 2,", "\"index\": 1,")).is_err());
    }
}

#[test]
#[ignore = "requires the baseline output from scripts/compare.sh"]
fn compare_reference() {
    use std::hint::black_box;
    let data = std::fs::read_to_string(std::env::var("KV_REFERENCE").unwrap()).unwrap();
    let values = -80001..=65536;
    assert_eq!(data.lines().count(), 145538);
    for (raw, line) in values.clone().zip(data.lines()) {
        let expected = if line == "NA" {
            None
        } else {
            Some(line.parse::<f64>().unwrap())
        };
        assert_eq!(optical(raw), expected, "raw {raw}");
    }
    let start = std::time::Instant::now();
    for _ in 0..100 {
        for i in values.clone() {
            black_box(optical(black_box(i)));
        }
    }
    println!(
        "RX conversion only, {:.2} ns/value",
        start.elapsed().as_nanos() as f64 / 14_553_800.
    );
}
