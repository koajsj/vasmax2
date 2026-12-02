package traffic

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"io"
	"os/exec"
	"strconv"
	"strings"
	"time"
)

type XrayStatsCollector struct {
	APIAddr  string
	XrayPath string
}

func NewXrayStatsCollector(apiAddr, xrayPath string) *XrayStatsCollector {
	if apiAddr == "" {
		apiAddr = "127.0.0.1:10085"
	}
	if xrayPath == "" {
		xrayPath = "/usr/local/xray-core/xray"
	}
	return &XrayStatsCollector{APIAddr: apiAddr, XrayPath: xrayPath}
}

// Collect reads and resets counters over the local Stats API. Values contain
// account-level bytes by authenticated core name, with no destination or IP.
func (x *XrayStatsCollector) Collect() (map[string][2]int64, error) {
	return x.collect(true)
}

// CollectCumulative reads counters without resetting them so an interrupted
// collection can be retried from the persisted baseline.
func (x *XrayStatsCollector) CollectCumulative() (map[string][2]int64, error) {
	return x.collect(false)
}

func (x *XrayStatsCollector) collect(reset bool) (map[string][2]int64, error) {
	const maxOutput = 32 << 20
	ctx, cancel := context.WithTimeout(context.Background(), 8*time.Second)
	defer cancel()

	args := []string{"api", "statsquery", "--server=" + x.APIAddr, "-pattern", "user>>>"}
	if reset {
		args = append(args, "-reset")
	}
	cmd := exec.CommandContext(ctx, x.XrayPath, args...)
	stdout, err := cmd.StdoutPipe()
	if err != nil {
		return nil, errors.New("could not read core statistics")
	}
	if err := cmd.Start(); err != nil {
		return nil, errors.New("could not start statistics query")
	}
	output, readErr := io.ReadAll(io.LimitReader(stdout, maxOutput+1))
	if readErr != nil || len(output) > maxOutput {
		cancel()
		_ = cmd.Wait()
		return nil, errors.New("statistics query output exceeded limits or could not be read")
	}
	if err := cmd.Wait(); err != nil {
		return nil, errors.New("statistics query failed")
	}

	return parseStatsOutput(string(output))
}

func parseStatsOutput(output string) (map[string][2]int64, error) {
	result := make(map[string][2]int64)
	output = strings.TrimSpace(output)
	if strings.HasPrefix(output, "{") {
		var response struct {
			Stat []struct {
				Name  string      `json:"name"`
				Value json.Number `json:"value"`
			} `json:"stat"`
		}
		if err := json.Unmarshal([]byte(output), &response); err != nil {
			return nil, errors.New("invalid JSON statistics response")
		}
		for _, stat := range response.Stat {
			if value, err := stat.Value.Int64(); err == nil {
				addStat(result, stat.Name, value)
			}
		}
		return result, nil
	}
	if !strings.HasPrefix(output, "stat:") {
		return nil, errors.New("unrecognized statistics response")
	}

	// Older binaries use multiline protobuf text output.
	scanner := bufio.NewScanner(strings.NewReader(output))
	var name string
	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		switch {
		case strings.HasPrefix(line, "name:"):
			name = strings.Trim(strings.TrimSpace(strings.TrimPrefix(line, "name:")), "\"")
		case strings.HasPrefix(line, "value:"):
			value, err := strconv.ParseInt(strings.TrimSpace(strings.TrimPrefix(line, "value:")), 10, 64)
			if err == nil {
				addStat(result, name, value)
			}
			name = ""
		}
	}
	if err := scanner.Err(); err != nil {
		return nil, errors.New("invalid text statistics response")
	}
	return result, nil
}

func addStat(result map[string][2]int64, name string, value int64) {
	if value <= 0 {
		return
	}
	parts := strings.Split(name, ">>>")
	if len(parts) != 4 || parts[0] != "user" || parts[1] == "" || parts[2] != "traffic" {
		return
	}
	counters := result[parts[1]]
	switch parts[3] {
	case "uplink":
		counters[0] += value
	case "downlink":
		counters[1] += value
	default:
		return
	}
	result[parts[1]] = counters
}
