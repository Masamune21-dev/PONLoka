package main

import (
	"github.com/gosnmp/gosnmp"
	"testing"
)

func TestSingleONU(t *testing.T) {
	row := targetONU{2, 1, 2, "ABCD30313233", 285278721}
	names := onuNames(row)
	if len(names) != 6 || names[3] != ".1.3.6.1.4.1.3902.1012.3.50.12.1.1.10.268566784.2.1" {
		t.Fatal(names)
	}
	vars := make([]gosnmp.SnmpPDU, len(names))
	for i, name := range names {
		vars[i] = gosnmp.SnmpPDU{Name: name, Value: 3}
	}
	vars[0].Value = []byte("ABCD0123")
	if onuResult(row, names, vars)["phase"] != 3 {
		t.Fatal("read failed")
	}
	vars[0].Value = []byte("ABCD4321")
	if onuResult(row, names, vars) != nil {
		t.Fatal("mismatch")
	}
}
