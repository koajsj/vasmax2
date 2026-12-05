package sysinfo

import (
	"bufio"
	"fmt"
	"io"
	"os"
	"regexp"
	"runtime"
	"strconv"
	"strings"
	"sync"
	"time"

	log "github.com/sirupsen/logrus"

	"vasmax/internal/api"
)

// StaticInfo 缓存启动时采集一次的静态系统信息
type StaticInfo struct {
	Hostname string
	CPUModel string
	IPv4     string
	IPv6     string
}

var (
	cachedStaticInfo StaticInfo
	staticInfoOnce   sync.Once
)

// InitStaticInfo 采集静态系统信息（hostname、cpu_model、ipv4、ipv6），仅执行一次
func InitStaticInfo() {
	staticInfoOnce.Do(func() {
		cachedStaticInfo.Hostname, _ = os.Hostname()
		cachedStaticInfo.CPUModel = readCPUModel()
		cachedStaticInfo.IPv4 = detectPublicIPv4()
		cachedStaticInfo.IPv6 = detectPublicIPv6()
		log.Infof("静态信息采集完成: hostname=%s, cpu_model=%s, ipv4=%s, ipv6=%s",
			cachedStaticInfo.Hostname, cachedStaticInfo.CPUModel,
			cachedStaticInfo.IPv4, cachedStaticInfo.IPv6)
	})
}

// CollectStatus 采集节点负载状态（用于 xboard 上报）
func CollectStatus() (*api.NodeStatus, error) {
	cpu, err := readCPUUsage()
	if err != nil {
		return nil, fmt.Errorf("读取 CPU 使用率: %w", err)
	}
	mem, err := readMemInfo()
	if err != nil {
		return nil, fmt.Errorf("读取 /proc/meminfo: %w", err)
	}
	disk, err := readDiskUsage("/")
	if err != nil {
		return nil, fmt.Errorf("读取根文件系统: %w", err)
	}
	network, err := readNetworkStats()
	if err != nil {
		return nil, fmt.Errorf("读取 /proc/net/dev: %w", err)
	}
	diskIO, err := readDiskIOStats()
	if err != nil {
		return nil, fmt.Errorf("读取 /proc/diskstats: %w", err)
	}
	uptime, err := readUptime()
	if err != nil {
		return nil, fmt.Errorf("读取 /proc/uptime: %w", err)
	}
	return &api.NodeStatus{
		CPU: cpu, Mem: mem.Mem, Swap: mem.Swap, Disk: disk,
		Network: network, DiskIO: diskIO, Uptime: uptime, Goroutines: runtime.NumGoroutine(),
		Hostname: cachedStaticInfo.Hostname, CPUModel: cachedStaticInfo.CPUModel,
		IPv4: cachedStaticInfo.IPv4, IPv6: cachedStaticInfo.IPv6,
	}, nil
}

type memResult struct {
	Mem  api.ResourceUsage
	Swap api.ResourceUsage
}

// readMemInfo 从 /proc/meminfo 读取内存信息
func readMemInfo() (*memResult, error) {
	f, err := os.Open("/proc/meminfo")
	if err != nil {
		return nil, err
	}
	defer f.Close()

	values := map[string]int64{
		"MemTotal:": -1, "MemAvailable:": -1, "SwapTotal:": -1, "SwapFree:": -1,
	}
	scanner := bufio.NewScanner(f)
	for scanner.Scan() {
		line := scanner.Text()
		parts := strings.Fields(line)
		if len(parts) < 2 {
			continue
		}
		if _, needed := values[parts[0]]; !needed {
			continue
		}
		value, err := strconv.ParseUint(parts[1], 10, 53)
		if err != nil {
			return nil, err
		}
		values[parts[0]] = int64(value) * 1024
	}
	if err := scanner.Err(); err != nil {
		return nil, err
	}
	for key, value := range values {
		if value < 0 {
			return nil, fmt.Errorf("缺少计量字段 %s", key)
		}
	}
	return &memResult{
		Mem:  api.ResourceUsage{Total: values["MemTotal:"], Used: values["MemTotal:"] - values["MemAvailable:"]},
		Swap: api.ResourceUsage{Total: values["SwapTotal:"], Used: values["SwapTotal:"] - values["SwapFree:"]},
	}, nil
}

// readCPUUsage 从 /proc/stat 读取 CPU 使用率（两次采样取差值）
func readCPUUsage() (float64, error) {
	read := func() (total, idle int64, err error) {
		f, err := os.Open("/proc/stat")
		if err != nil {
			return 0, 0, err
		}
		defer f.Close()
		scanner := bufio.NewScanner(f)
		if !scanner.Scan() {
			return 0, 0, fmt.Errorf("读取 /proc/stat 失败")
		}
		fields := strings.Fields(scanner.Text())
		if len(fields) < 5 || fields[0] != "cpu" {
			return 0, 0, fmt.Errorf("解析 /proc/stat 失败")
		}
		for i := 1; i < min(len(fields), 9); i++ {
			v, err := strconv.ParseInt(fields[i], 10, 64)
			if err != nil {
				return 0, 0, err
			}
			total += v
			if i == 4 {
				idle = v
			}
		}
		return total, idle, nil
	}

	total1, idle1, err := read()
	if err != nil {
		return 0, err
	}

	time.Sleep(500 * time.Millisecond)

	total2, idle2, err := read()
	if err != nil {
		return 0, err
	}

	totalDelta := float64(total2 - total1)
	idleDelta := float64(idle2 - idle1)
	if totalDelta <= 0 || idleDelta < 0 || idleDelta > totalDelta {
		return 0, fmt.Errorf("CPU 计数在采样期间没有有效增长")
	}
	return (totalDelta - idleDelta) / totalDelta * 100, nil
}

// readNetworkStats 从 /proc/net/dev 读取网络流量，汇总物理网卡（排除 lo/docker/veth/br-）
func readNetworkStats() (api.NetworkUsage, error) {
	f, err := os.Open("/proc/net/dev")
	if err != nil {
		return api.NetworkUsage{}, err
	}
	defer f.Close()
	return parseNetworkStats(f)
}

// isVirtualInterface 判断网络接口是否为虚拟接口（应排除）
func isVirtualInterface(name string) bool {
	return name == "lo" ||
		strings.HasPrefix(name, "docker") ||
		strings.HasPrefix(name, "veth") ||
		strings.HasPrefix(name, "br-")
}

// parseNetworkStats 从 reader 解析 /proc/net/dev 格式内容，汇总物理网卡流量
func parseNetworkStats(r io.Reader) (api.NetworkUsage, error) {
	var result api.NetworkUsage
	scanner := bufio.NewScanner(r)
	for scanner.Scan() {
		line := scanner.Text()
		// 跳过头部行（不含 ":"）
		idx := strings.Index(line, ":")
		if idx < 0 {
			continue
		}
		iface := strings.TrimSpace(line[:idx])

		// 排除虚拟接口
		if isVirtualInterface(iface) {
			continue
		}

		fields := strings.Fields(line[idx+1:])
		if len(fields) < 9 {
			return api.NetworkUsage{}, fmt.Errorf("网卡 %s 计数不完整", iface)
		}

		recv, err := strconv.ParseInt(fields[0], 10, 64)
		if err != nil {
			return api.NetworkUsage{}, err
		}
		sent, err := strconv.ParseInt(fields[8], 10, 64)
		if err != nil {
			return api.NetworkUsage{}, err
		}
		result.Recv += recv
		result.Sent += sent
	}
	return result, scanner.Err()
}

// physicalDiskRe 匹配物理磁盘设备名（sda/vda/nvme0n1 等，排除分区如 sda1）
var physicalDiskRe = regexp.MustCompile(`^(sd|vd)[a-z]$|^nvme\d+n\d+$`)

// readDiskIOStats 从 /proc/diskstats 读取磁盘 IO，仅统计物理磁盘
func readDiskIOStats() (api.DiskIOUsage, error) {
	f, err := os.Open("/proc/diskstats")
	if err != nil {
		return api.DiskIOUsage{}, err
	}
	defer f.Close()

	var result api.DiskIOUsage
	scanner := bufio.NewScanner(f)
	for scanner.Scan() {
		fields := strings.Fields(scanner.Text())
		if len(fields) < 10 {
			continue
		}
		device := fields[2]
		if !physicalDiskRe.MatchString(device) {
			continue
		}

		// field 6 = sectors read, field 10 = sectors written (512 bytes per sector)
		readSectors, err := strconv.ParseUint(fields[5], 10, 54)
		if err != nil {
			return api.DiskIOUsage{}, err
		}
		writeSectors, err := strconv.ParseUint(fields[9], 10, 54)
		if err != nil {
			return api.DiskIOUsage{}, err
		}
		result.Read += int64(readSectors) * 512
		result.Write += int64(writeSectors) * 512
	}
	return result, scanner.Err()
}

// readUptime 从 /proc/uptime 读取系统运行时间（秒）
func readUptime() (int64, error) {
	data, err := os.ReadFile("/proc/uptime")
	if err != nil {
		return 0, err
	}
	fields := strings.Fields(string(data))
	if len(fields) < 1 {
		return 0, fmt.Errorf("缺少运行时间")
	}
	val, err := strconv.ParseFloat(fields[0], 64)
	if err != nil {
		return 0, err
	}
	return int64(val), nil
}

// readCPUModel 从 /proc/cpuinfo 读取 CPU 型号
func readCPUModel() string {
	f, err := os.Open("/proc/cpuinfo")
	if err != nil {
		log.Warn("读取 /proc/cpuinfo 失败: ", err)
		return ""
	}
	defer f.Close()

	scanner := bufio.NewScanner(f)
	for scanner.Scan() {
		line := scanner.Text()
		if strings.HasPrefix(line, "model name") {
			idx := strings.Index(line, ":")
			if idx >= 0 {
				return strings.TrimSpace(line[idx+1:])
			}
		}
	}
	log.Warn("未找到 CPU model name 信息")
	return ""
}
