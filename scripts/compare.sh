#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
baseline=fe3425594f5492ede41f8cf644e843459320c732
work=$(mktemp -d)
git -C "${1:?Pass a legacy checkout containing the PRD commit}" archive "$baseline" go.mod go.sum cmd/kv-snmp-poller | tar -x -C "$work"
cp scripts/reference.go.txt "$work/cmd/kv-snmp-poller/reference_test.go"
(cd "$work" && go test -count=1 -bench=BenchmarkRX ./cmd/kv-snmp-poller)
cd engine
KV_REFERENCE="$work/cmd/kv-snmp-poller/reference.txt" cargo test --locked --release compare_reference -- --ignored --nocapture
cargo run --release --locked | cmp - fixtures/normalized.json
