// Read the root shelf and its direct children. C300 can report line cards
// as chassis, so entPhysicalClass alone does not identify the shelf.
package main

import (
	"encoding/json"
	"fmt"
	"os"
	"sort"
	"strconv"
	"strings"
	"time"

	"github.com/gosnmp/gosnmp"
)

const entity = ".1.3.6.1.2.1.47.1.1.1.1."

type card struct {
	Index       int    `json:"index"`
	Description string `json:"description"`
	Model       string `json:"model"`
	Serial      string `json:"serial"`
	Software    string `json:"software"`
	Firmware    string `json:"firmware"`
}

func inventory(c *gosnmp.GoSNMP) map[string]interface{} {
	result := map[string]interface{}{}
	rows := map[int]map[string]string{}
	parents := map[int]int{}
	root := 0
	for _, col := range []string{"4", "2", "13", "11", "9", "10"} {
		prefix := entity + col + "."
		err := c.BulkWalk(entity+col, func(p gosnmp.SnmpPDU) error {
			idx, e := strconv.Atoi(strings.TrimPrefix(p.Name, prefix))
			if e != nil || idx <= 0 {
				return fmt.Errorf("invalid entity index")
			}
			if col == "4" {
				parent, ok := p.Value.(int)
				if !ok || len(parents) >= 512 {
					return fmt.Errorf("invalid entity hierarchy")
				}
				if parent == 0 {
					if root != 0 {
						return fmt.Errorf("ambiguous shelf")
					}
					root = idx
				}
				parents[idx] = parent
				rows[idx] = map[string]string{}
			} else if v, ok := p.Value.([]byte); ok && rows[idx] != nil {
				rows[idx][col] = strings.TrimSpace(string(v))
			}
			return nil
		})
		if err != nil {
			return result
		}
	}
	return assemble(root, parents, rows)
}

func assemble(root int, parents map[int]int, rows map[int]map[string]string) map[string]interface{} {
	result := map[string]interface{}{}
	shelf := rows[root]
	label := strings.ToLower(shelf["2"] + " " + shelf["13"])
	if root <= 0 || (!strings.Contains(label, "shelf") && !strings.Contains(label, "chassis")) {
		return result
	}
	if serial := shelf["11"]; strings.Trim(serial, "0") != "" {
		result["chassis_serial"] = serial
	}
	cards := []card{}
	for idx, fields := range rows {
		if parents[idx] != root || fields["13"] == "" {
			continue
		}
		cards = append(cards, card{idx, fields["2"], fields["13"], fields["11"], fields["10"], fields["9"]})
	}
	sort.Slice(cards, func(i, j int) bool { return cards[i].Index < cards[j].Index })
	result["cards"] = cards
	return result
}

func main() {
	if len(os.Args) != 3 && len(os.Args) != 4 {
		os.Exit(1)
	}
	port, err := strconv.ParseUint(os.Args[2], 10, 16)
	if err != nil || port == 0 {
		os.Exit(1)
	}
	c := &gosnmp.GoSNMP{Target: os.Args[1], Port: uint16(port), Community: os.Getenv("KV_SNMP_COMMUNITY"), Version: gosnmp.Version2c, Timeout: 2 * time.Second, Retries: 0, MaxRepetitions: 16}
	if c.Connect() != nil {
		os.Exit(1)
	}
	defer c.Conn.Close()
	if len(os.Args) == 4 {
		if os.Args[3] == "deleted" {
			json.NewEncoder(os.Stdout).Encode(deleted(c))
			return
		}
		if os.Args[3] == "port" {
			var rows []targetONU
			if json.NewDecoder(os.Stdin).Decode(&rows) != nil {
				os.Exit(1)
			}
			json.NewEncoder(os.Stdout).Encode(inspectPort(rows, c.Get))
			return
		}
		if os.Args[3] == "onu" {
			json.NewEncoder(os.Stdout).Encode(checkONU(c))
			return
		}
		json.NewEncoder(os.Stdout).Encode(measurements(c, os.Args[3] == "c600"))
		return
	}
	json.NewEncoder(os.Stdout).Encode(inventory(c))
}
