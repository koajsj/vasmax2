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

// CollectCumulative reads counters without resetting them so an interrupted
// collection can be retried from the persisted baseline.
func (x *XrayStatsCollector) CollectCumulative() (map[string][2]int64, error) {
	const maxOutput = 32 << 20
	ctx, cancel := context.WithTimeout(context.Background(), 8*time.Second)
	defer cancel()

	args := []string{"api", "statsquery", "--server=" + x.APIAddr, "-pattern", "user>>>"}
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
	seen := make(map[string]struct{})
	record := func(name string, value int64) error {
		user, direction, ok := statDirection(name)
		if !ok || value < 0 {
			return errors.New("invalid traffic counter")
		}
		if _, exists := seen[name]; exists {
			return errors.New("duplicate traffic counter")
		}
		seen[name] = struct{}{}
		counters := result[user]
		counters[direction] = value
		result[user] = counters
		return nil
	}

	output = strings.TrimSpace(output)
	if strings.HasPrefix(output, "{") {
		var response struct {
			Stat []struct {
				Name  string          `json:"name"`
				Value json.RawMessage `json:"value"`
			} `json:"stat"`
		}
		if err := json.Unmarshal([]byte(output), &response); err != nil {
			return nil, errors.New("invalid JSON statistics response")
		}
		for _, stat := range response.Stat {
			// Xray omits the protobuf scalar when the counter is zero.
			var value int64
			if len(stat.Value) > 0 {
				var number json.Number
				if err := json.Unmarshal(stat.Value, &number); err != nil {
					return nil, errors.New("invalid JSON traffic counter")
				}
				var err error
				value, err = number.Int64()
				if err != nil {
					return nil, errors.New("invalid JSON traffic counter")
				}
			}
			if err := record(stat.Name, value); err != nil {
				return nil, err
			}
		}
		return result, nil
	}
	if !strings.HasPrefix(output, "stat:") {
		return nil, errors.New("unrecognized statistics response")
	}

	// Older binaries use multiline protobuf text and may omit zero values.
	scanner := bufio.NewScanner(strings.NewReader(output))
	var name string
	var value int64
	inside, valueSeen := false, false
	for scanner.Scan() {
		line := strings.TrimSpace(scanner.Text())
		switch {
		case line == "":
			continue
		case strings.HasPrefix(line, "stat:") && strings.TrimSpace(strings.TrimPrefix(line, "stat:")) == "{" && !inside:
			inside, name, value, valueSeen = true, "", 0, false
		case inside && strings.HasPrefix(line, "name:") && name == "":
			var err error
			name, err = strconv.Unquote(strings.TrimSpace(strings.TrimPrefix(line, "name:")))
			if err != nil || name == "" {
				return nil, errors.New("invalid text traffic counter name")
			}
		case inside && strings.HasPrefix(line, "value:") && !valueSeen:
			var err error
			value, err = strconv.ParseInt(strings.TrimSpace(strings.TrimPrefix(line, "value:")), 10, 64)
			if err != nil {
				return nil, errors.New("invalid text traffic counter")
			}
			valueSeen = true
		case inside && line == "}":
			if err := record(name, value); err != nil {
				return nil, err
			}
			inside = false
		default:
			return nil, errors.New("invalid text statistics response")
		}
	}
	if scanner.Err() != nil || inside {
		return nil, errors.New("incomplete text statistics response")
	}
	return result, nil
}

func statDirection(name string) (string, int, bool) {
	parts := strings.Split(name, ">>>")
	if len(parts) != 4 || parts[0] != "user" || parts[1] == "" || parts[2] != "traffic" {
		return "", 0, false
	}
	switch parts[3] {
	case "uplink":
		return parts[1], 0, true
	case "downlink":
		return parts[1], 1, true
	default:
		return "", 0, false
	}
}
