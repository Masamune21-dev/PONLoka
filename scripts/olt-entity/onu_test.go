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

func TestMissingInstancesRequirePositiveAgentReply(t *testing.T) {
	names := []string{"sn", "phase", "uptime"}
	vars := []gosnmp.SnmpPDU{{Name: "sn", Type: gosnmp.NoSuchInstance}, {Name: "phase", Type: gosnmp.NoSuchInstance}, {Name: "uptime", Type: gosnmp.TimeTicks, Value: uint32(100)}}
	if !absent(names, vars) {
		t.Fatal("expected absence")
	}
	for i := range vars {
		original := vars[i]
		vars[i].Type = gosnmp.NoSuchObject
		if absent(names, vars) {
			t.Fatal("unexpected type accepted")
		}
		vars[i] = original
	}
	vars[0].Name = "other"
	if absent(names, vars) || absent(names, nil) {
		t.Fatal("invalid reply")
	}
}

func TestPortBatch(t *testing.T) {
	rows := []targetONU{}
	for i := 1; i <= 7; i++ {
		rows = append(rows, targetONU{2, 1, i, "ABCD30313233", 0})
	}
	calls := 0
	get := func(names []string) (*gosnmp.SnmpPacket, error) {
		calls++
		if len(names) > 15 {
			t.Fatal("large packet")
		}
		p := &gosnmp.SnmpPacket{}
		for i, name := range names {
			v := gosnmp.SnmpPDU{Name: name, Value: 3}
			if i%5 == 0 {
				v.Value = []byte("ABCD0123")
			}
			if calls == 1 && i == 0 {
				v.Value = []byte("ABCD1234")
			}
			p.Variables = append(p.Variables, v)
		}
		return p, nil
	}
	out := inspectPort(rows, get)
	if len(out) != 6 || out[1] != nil || out[7]["phase"] != 3 || calls != 3 {
		t.Fatal(out, calls)
	}
	rows[3].Port = 2
	if inspectPort(rows, get) != nil {
		t.Fatal("mixed ports")
	}
}
