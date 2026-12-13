package main

import (
	"encoding/json"
	"fmt"
	"os"
	"time"

	"github.com/gosnmp/gosnmp"
)

type targetONU struct {
	Slot      int
	Port      int
	Index     int
	Serial    string
	PortIndex int
}

func onuNames(t targetONU) []string {
	if t.Slot < 1 || t.Slot > 255 || t.Port < 1 || t.Port > 255 || t.Index < 1 || t.Index > 32767 || t.Serial == "" {
		return nil
	}
	const base = ".1.3.6.1.4.1.3902.1012.3."
	suffix := fmt.Sprintf(".%d.%d", 0x10000000|(t.Slot<<16)|(t.Port<<8), t.Index)
	names := []string{base + "28.1.1.5" + suffix, base + "28.2.1.4" + suffix, base + "28.1.1.17" + suffix, base + "50.12.1.1.10" + suffix + ".1", base + "50.12.1.1.14" + suffix + ".1"}
	if t.PortIndex > 0 {
		names = append(names, fmt.Sprintf(".1.3.6.1.4.1.3902.1082.500.10.2.3.10.1.2.%d.%d", t.PortIndex, t.Index))
	}
	return names
}

func onuResult(t targetONU, names []string, vars []gosnmp.SnmpPDU) map[string]interface{} {
	if len(names) < 5 || len(vars) != len(names) {
		return nil
	}
	for i, v := range vars {
		if v.Name != names[i] {
			return nil
		}
	}
	b, _ := vars[0].Value.([]byte)
	if serial(b) != t.Serial || t.Serial == "" {
		return nil
	}
	result := map[string]interface{}{"serial": t.Serial}
	for i, key := range []string{"phase", "admin", "rx", "tx", "distance"} {
		if i+1 >= len(vars) {
			break
		}
		if value, ok := vars[i+1].Value.(int); ok {
			result[key] = value
		}
	}
	if result["phase"] == nil {
		return nil
	}
	return result
}

func checkONU(c *gosnmp.GoSNMP) map[string]interface{} {
	var t targetONU
	if json.NewDecoder(os.Stdin).Decode(&t) != nil {
		return nil
	}
	names := onuNames(t)
	if names == nil {
		return nil
	}
	packet, err := c.Get(names)
	if err != nil || packet.Error != gosnmp.NoError {
		return nil
	}
	return onuResult(t, names, packet.Variables)
}

// An absent serial alone could mean the agent did not serve the table.
// Require the exact phase instance to be absent too, alongside a valid uptime.
func absent(names []string, vars []gosnmp.SnmpPDU) bool {
	if len(names) != 3 || len(vars) != 3 {
		return false
	}
	for i, n := range names {
		if vars[i].Name != n {
			return false
		}
	}
	return vars[0].Type == gosnmp.NoSuchInstance && vars[1].Type == gosnmp.NoSuchInstance && vars[2].Type == gosnmp.TimeTicks
}

func deleted(c *gosnmp.GoSNMP) bool {
	var t targetONU
	if json.NewDecoder(os.Stdin).Decode(&t) != nil {
		return false
	}
	names := onuNames(t)
	if len(names) < 2 {
		return false
	}
	names = append(names[:2], ".1.3.6.1.2.1.1.3.0")
	for attempt := 0; attempt < 2; attempt++ {
		if attempt > 0 {
			time.Sleep(250 * time.Millisecond)
		}
		p, err := c.Get(names)
		if err != nil || p.Error != gosnmp.NoError || !absent(names, p.Variables) {
			return false
		}
	}
	return true
}

type batchGet func([]string) (*gosnmp.SnmpPacket, error)

// Query only registered indices on a single PON. Limit response size for C3xx agents.
func inspectPort(rows []targetONU, get batchGet) map[int]map[string]interface{} {
	if len(rows) == 0 || len(rows) > 256 {
		return nil
	}
	out := map[int]map[string]interface{}{}
	first := rows[0]
	for len(rows) > 0 {
		size := 3
		if size > len(rows) {
			size = len(rows)
		}
		names := []string{}
		for _, t := range rows[:size] {
			if t.Slot != first.Slot || t.Port != first.Port || t.PortIndex != first.PortIndex {
				return nil
			}
			cols := onuNames(t)
			if len(cols) == 0 {
				return nil
			}
			names = append(names, cols...)
		}
		p, err := get(names)
		if err != nil || p.Error != gosnmp.NoError || len(p.Variables) != len(names) {
			return nil
		}
		width := len(names) / size
		for i, t := range rows[:size] {
			a, b := i*width, (i+1)*width
			if value := onuResult(t, names[a:b], p.Variables[a:b]); value != nil {
				out[t.Index] = value
			}
		}
		rows = rows[size:]
	}
	return out
}
