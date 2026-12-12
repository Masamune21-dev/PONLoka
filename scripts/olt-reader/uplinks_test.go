package main

import "testing"

func TestUplinkDiscovery(t *testing.T) {
	names := map[string]string{
		joinOID(ifName, "34"): "gei_1/4/1",
		joinOID(ifName, "88"): "gpon-olt_1/2/1",
		joinOID(ifName, "89"): "xgei_1/19/1.100",
		joinOID(ifName, "90"): "xgei_1/19/1:5",
	}
	descriptions := map[string]string{
		joinOID(ifDescr, "34"): "xgei_1/4/1",
		joinOID(ifDescr, "7"):  " XGEI_1/19/2 ",
	}
	result := discoverUplinks(names, descriptions, map[string]string{joinOID(ifOperStatus, "7"): "1", joinOID(ifOperStatus, "34"): "2"})
	if len(result) != 2 || result[0].Name != "xgei_1/19/2" || result[0].Link != 1 || result[1].Name != "gei_1/4/1" || result[1].Link != 2 {
		t.Fatal(result)
	}
}
