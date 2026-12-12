package main

import (
	"encoding/hex"
	"encoding/json"
	"fmt"
	"github.com/gosnmp/gosnmp"
	"os"
	"strconv"
	"strings"
	"time"
)

type candidate struct {
	Serial string `json:"serial"`
	Slot   int    `json:"slot"`
	Port   int    `json:"port"`
}
type counter struct {
	In  string `json:"in"`
	Out string `json:"out"`
}

func serial(b []byte) string {
	if len(b) != 8 {
		return ""
	}
	for _, c := range b[:4] {
		if c < 'A' || c > 'Z' {
			return strings.ToUpper(hex.EncodeToString(b))
		}
	}
	return string(b[:4]) + strings.ToUpper(hex.EncodeToString(b[4:]))
}
func discovery(c *gosnmp.GoSNMP, titan bool) ([]candidate, error) {
	oid := ".1.3.6.1.4.1.3902.1012.3.13.3.1.2"
	if titan {
		oid = ".1.3.6.1.4.1.3902.1082.500.2.2.11.2.1.2"
	}
	found := []candidate{}
	err := c.BulkWalk(oid, func(p gosnmp.SnmpPDU) error {
		parts := strings.Split(strings.TrimPrefix(p.Name, oid+"."), ".")
		b, _ := p.Value.([]byte)
		sn := serial(b)
		if len(parts) != 2 || sn == "" || len(found) >= 4096 {
			return fmt.Errorf("incomplete discovery")
		}
		idx, e := strconv.Atoi(parts[0])
		if e != nil {
			return e
		}
		if !titan {
			idx >>= 8
		}
		found = append(found, candidate{sn, (idx >> 8) & 255, idx & 255})
		return nil
	})
	return found, err
}
func measurements(c *gosnmp.GoSNMP, titan bool) map[string]interface{} {
	result := map[string]interface{}{}
	if found, e := discovery(c, titan); e == nil {
		result["discovery"] = found
	}
	inputs := []int{}
	if json.NewDecoder(os.Stdin).Decode(&inputs) != nil || len(inputs) == 0 || len(inputs) > 512 {
		return result
	}
	const ifBase = ".1.3.6.1.2.1.31.1.1.1."
	counters := map[int]counter{}
	for i := 0; i < len(inputs); i += 6 {
		names := []string{}
		for j := i; j < i+6 && j < len(inputs); j++ {
			for _, col := range []string{"6.", "10."} {
				names = append(names, ifBase+col+strconv.Itoa(inputs[j]))
			}
		}
		packet, err := c.Get(names)
		if err != nil || packet.Error != gosnmp.NoError || len(packet.Variables) != len(names) {
			break
		}
		for j := 0; j < len(names); j += 2 {
			a, b := packet.Variables[j], packet.Variables[j+1]
			if a.Name != names[j] || b.Name != names[j+1] || a.Type != gosnmp.Counter64 || b.Type != gosnmp.Counter64 {
				continue
			}
			counters[inputs[i+j/2]] = counter{fmt.Sprint(a.Value), fmt.Sprint(b.Value)}
		}
	}
	result["counters"] = counters
	result["counter_time"] = time.Now().Unix()
	if titan {
		return result
	}
	c.MaxRepetitions = 32
	for _, metric := range []struct{ name, oid string }{
		{"distance", ".1.3.6.1.4.1.3902.1082.500.10.2.3.10.1.2"},
		{"tx", ".1.3.6.1.4.1.3902.1012.3.50.12.1.1.14"},
	} {
		values := map[string]int{}
		err := c.BulkWalk(metric.oid, func(p gosnmp.SnmpPDU) error {
			v, ok := p.Value.(int)
			if !ok {
				return nil
			}
			suffix := strings.TrimPrefix(p.Name, metric.oid+".")
			if len(values) > 65536 {
				return fmt.Errorf("too many rows")
			}
			values[suffix] = v
			return nil
		})
		if err == nil {
			result[metric.name] = values
		}
	}
	return result
}
