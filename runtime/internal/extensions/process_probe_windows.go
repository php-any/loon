//go:build windows

package extensions

import (
	"syscall"

	"golang.org/x/sys/windows"
)

func probeProcess(pid int) (processProbeResult, bool) {
	handle, err := windows.OpenProcess(windows.PROCESS_QUERY_LIMITED_INFORMATION, false, uint32(pid))
	if err != nil {
		return processProbeResult{}, false
	}
	defer windows.CloseHandle(handle)

	var buffer [windows.MAX_PATH]uint16
	size := uint32(len(buffer))
	if err := windows.QueryFullProcessImageName(handle, 0, &buffer[0], &size); err != nil {
		return processProbeResult{}, false
	}
	executable := syscall.UTF16ToString(buffer[:size])

	var created, exit, kernel, user windows.Filetime
	if err := windows.GetProcessTimes(handle, &created, &exit, &kernel, &user); err != nil {
		return processProbeResult{}, false
	}
	ticks := filetimeToDotNetTicks(created)
	return processProbeResult{
		Executable:   executable,
		Started:      formatDotNetTicksISO(ticks),
		StartedTicks: ticks,
	}, true
}

func killProcess(pid int) error {
	handle, err := windows.OpenProcess(windows.PROCESS_TERMINATE, false, uint32(pid))
	if err != nil {
		return err
	}
	defer windows.CloseHandle(handle)
	return windows.TerminateProcess(handle, 1)
}

func filetimeToDotNetTicks(file windows.Filetime) int64 {
	high := int64(file.HighDateTime)
	low := int64(file.LowDateTime)
	fileTicks := (high << 32) | low
	return fileTicks + dotnetEpochTicks
}
