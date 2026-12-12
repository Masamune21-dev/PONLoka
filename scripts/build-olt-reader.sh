#!/bin/sh
set -eu
cd "$(dirname "$0")"
output=../apps/control-plane/storage/app/private
mkdir -p "$output"
go test -mod=readonly ./olt-reader ./olt-entity
go build -mod=readonly -trimpath -o "$output/olt-reader" ./olt-reader
go build -mod=readonly -trimpath -o "$output/olt-entity" ./olt-entity
