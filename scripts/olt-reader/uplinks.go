package main

import (
	"github.com/gosnmp/gosnmp"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

type uplink struct {
	Index int    `json:"index"`
	Name  string `json:"name"`
	Link  int    `json:"link"`
	Admin int    `json:"admin"`
	Speed int    `json:"speed"`
}

// Reuse the same IF-MIB snapshot as GPON. Never infer ports from the board model.
var uplinkName = regexp.MustCompile("(?i)^(x?gei[_-][0-9]+/[0-9]+/[0-9]+)$")

func discoverUplinks(names, descriptions, statuses map[string]string) []uplink {
	result := []uplink{}
	seen := map[int]bool{}
	for _, base := range []string{ifName, ifDescr} {
		rows := names
		if base == ifDescr {
			rows = descriptions
		}
		for oid, label := range rows {
			index, ok := extractIndex(oid, base)
			if !ok || index <= 0 || seen[index] {
				continue
			}
			name := strings.ToLower(strings.TrimSpace(label))
			if !uplinkName.MatchString(name) {
				continue
			}
			seen[index] = true
			code, _ := intFromString(statuses[joinOID(ifOperStatus, strconv.Itoa(index))])
			result = append(result, uplink{Index: index, Name: name, Link: code})
		}
	}
	sort.Slice(result, func(i, j int) bool { return result[i].Index < result[j].Index })
	return result
}

// Optional IF-MIB admin status and ifHighSpeed (Mbps). A missed GET must
// not discard discovery or delay a complete ONU poll with repeated timeouts.
func (c *collector) uplinkDetails(ports []uplink) {
	for i := 0; i < len(ports) && i < 96; i += 6 {
		oids := []string{}
		for j := i; j < i+6 && j < len(ports); j++ {
			suffix := strconv.Itoa(ports[j].Index)
			oids = append(oids, ".1.3.6.1.2.1.2.2.1.7."+suffix, ".1.3.6.1.2.1.31.1.1.1.15."+suffix)
		}
		reply, err := c.snmp.Get(oids)
		if err != nil || reply.Error != gosnmp.NoError || len(reply.Variables) != len(oids) {
			return
		}
		for k, v := range reply.Variables {
			if v.Name != oids[k] || (v.Type != gosnmp.Integer && v.Type != gosnmp.Gauge32) {
				continue
			}
			n := int(gosnmp.ToBigInt(v.Value).Int64())
			if k%2 == 0 {
				ports[i+k/2].Admin = n
			} else {
				ports[i+k/2].Speed = n
			}
		}
	}
}
