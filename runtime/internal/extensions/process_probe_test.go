//go:build !windows

package extensions

import (
	"os/exec"
	"testing"
	"time"
)

func TestProcessProbeMatchesChild(t *testing.T) {
	cmd := exec.Command("sleep", "30")
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	defer func() {
		_ = cmd.Process.Kill()
		_ = cmd.Wait()
	}()
	result, alive := probeProcess(cmd.Process.Pid)
	if !alive {
		t.Fatal("expected child to be alive")
	}
	if result.Executable == "" {
		t.Fatalf("empty executable for pid %d", cmd.Process.Pid)
	}
	if result.StartedTicks <= 0 {
		t.Fatal("expected started ticks")
	}
	if result.Started == "" {
		t.Fatal("expected started timestamp")
	}
}

func TestProcessProbeMissingPid(t *testing.T) {
	_, alive := probeProcess(99999999)
	if alive {
		t.Fatal("expected missing pid to be absent")
	}
}

func TestKillProcess(t *testing.T) {
	cmd := exec.Command("sleep", "60")
	if err := cmd.Start(); err != nil {
		t.Fatal(err)
	}
	pid := cmd.Process.Pid
	if err := killProcess(pid); err != nil {
		t.Fatal(err)
	}
	time.Sleep(200 * time.Millisecond)
	if _, alive := probeProcess(pid); alive {
		t.Fatal("process should be gone")
	}
}