package main

import "testing"

func TestPhysicalInventory(t *testing.T) {
	parents := map[int]int{1: 0, 30: 1, 110: 1, 111: 110, 2: 1}
	rows := map[int]map[string]string{
		1:   {"2": "C300 shelf type A-19", "11": "012345678912"},
		30:  {"13": "GTGH", "11": "CARD", "10": "V2.1.0"},
		110: {"13": "SCXN", "9": "V2.1.0"},
		111: {"13": "Child"},
		2:   {"13": ""},
	}
	result := assemble(1, parents, rows)
	if result["chassis_serial"] != "012345678912" {
		t.Fatal("missing root serial")
	}
	cards := result["cards"].([]card)
	if len(cards) != 2 || cards[0].Index != 30 || cards[1].Index != 110 || cards[0].Serial != "CARD" || cards[0].Software != "V2.1.0" || cards[1].Firmware != "V2.1.0" {
		t.Fatal("incorrect card hierarchy or version")
	}
	for _, root := range []map[string]string{{"13": "IEC_SHELF"}, {"2": "Power card", "11": "POWER"}, {"13": "IEC_SHELF", "11": "000000000000"}} {
		rows[1] = root
		if _, ok := assemble(1, parents, rows)["chassis_serial"]; ok {
			t.Fatal("invalid shelf identity")
		}
	}
}

func TestDiscoverySerial(t *testing.T) {
	if serial([]byte("ABCD0123")) != "ABCD30313233" || serial([]byte("ZTE")) != "" || serial([]byte("12CD0123")) != "3132434430313233" {
		t.Fatal("bad discovery serial")
	}
}
