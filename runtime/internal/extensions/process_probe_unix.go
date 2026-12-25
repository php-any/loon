//go:build !windows

package extensions

import (
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
)

func probeProcess(pid int) (processProbeResult, bool) {
	if err := syscall.Kill(pid, 0); err != nil {
		return processProbeResult{}, false
	}
	executable, err := os.Readlink(filepath.Join("/proc", strconv.Itoa(pid), "exe"))
	if err != nil {
		return processProbeResult{}, false
	}
	ticks, ok := processStartTicks(pid)
	if !ok {
		return processProbeResult{}, false
	}
	return processProbeResult{
		Executable:   executable,
		Started:      formatDotNetTicksISO(ticks),
		StartedTicks: ticks,
	}, true
}

func killProcess(pid int) error {
	return syscall.Kill(pid, syscall.SIGKILL)
}

func processStartTicks(pid int) (int64, bool) {
	stat, err := os.ReadFile(filepath.Join("/proc", strconv.Itoa(pid), "stat"))
	if err != nil {
		return 0, false
	}
	after := strings.LastIndex(string(stat), ") ")
	if after < 0 {
		return 0, false
	}
	fields := strings.Fields(string(stat)[after+2:])
	if len(fields) < 20 {
		return 0, false
	}
	startTicks, err := strconv.ParseUint(fields[19], 10, 64)
	if err != nil {
		return 0, false
	}
	hertz, err := readProcHertz()
	if err != nil {
		return 0, false
	}
	btime, err := kernelBootTime()
	if err != nil {
		return 0, false
	}
	return btime*10000000 + int64(startTicks)*10000000/int64(hertz) + dotnetEpochTicks, true
}

func readProcHertz() (uint64, error) {
	if value := os.Getenv("LOOM_PROC_HZ"); value != "" {
		return strconv.ParseUint(value, 10, 64)
	}
	return 100, nil
}

func kernelBootTime() (int64, error) {
	data, err := os.ReadFile("/proc/stat")
	if err != nil {
		return 0, err
	}
	for _, line := range strings.Split(string(data), "\n") {
		if !strings.HasPrefix(line, "btime ") {
			continue
		}
		fields := strings.Fields(line)
		if len(fields) < 2 {
			break
		}
		return strconv.ParseInt(fields[1], 10, 64)
	}
	return 0, fmt.Errorf("missing btime in /proc/stat")
}
