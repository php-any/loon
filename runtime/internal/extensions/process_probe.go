package extensions

import (
	"encoding/json"
	"fmt"
	"time"

	"github.com/php-any/origami/data"
	"github.com/php-any/origami/node"
	"github.com/php-any/origami/utils"
)

const dotnetEpochTicks int64 = 621355968000000000

func formatDotNetTicksISO(ticks int64) string {
	afterEpoch := ticks - dotnetEpochTicks
	seconds := afterEpoch / 10000000
	fraction := afterEpoch % 10000000
	if fraction < 0 {
		fraction += 10000000
		seconds--
	}
	utc := time.Unix(seconds, fraction*100).UTC()
	return fmt.Sprintf("%04d-%02d-%02dT%02d:%02d:%02d.%07dZ",
		utc.Year(), int(utc.Month()), utc.Day(),
		utc.Hour(), utc.Minute(), utc.Second(), fraction)
}

func ticksToTime(ticks int64) time.Time {
	afterEpoch := ticks - dotnetEpochTicks
	seconds := afterEpoch / 10000000
	remainder := afterEpoch % 10000000
	if remainder < 0 {
		remainder += 10000000
		seconds--
	}
	return time.Unix(seconds, remainder*100).UTC()
}

func unixNanoToDotNetTicks(unixNano int64) int64 {
	return unixNano/100 + dotnetEpochTicks
}

type processProbeResult struct {
	Executable  string `json:"executable"`
	Started     string `json:"started"`
	StartedTicks int64  `json:"started_ticks"`
}

type processProbe struct{}

func (*processProbe) GetName() string            { return "Loom\\Native\\processProbe" }
func (*processProbe) GetModifier() data.Modifier { return data.ModifierPublic }
func (*processProbe) GetIsStatic() bool          { return true }
func (*processProbe) GetReturnType() data.Types  { return data.NewBaseType("string") }
func (*processProbe) GetParams() []data.GetValue {
	return []data.GetValue{
		node.NewParameter(nil, "pid", 0, nil, data.NewBaseType("int")),
	}
}
func (*processProbe) GetVariables() []data.Variable {
	return []data.Variable{
		node.NewVariable(nil, "pid", 0, data.NewBaseType("int")),
	}
}
func (*processProbe) Call(ctx data.Context) (data.GetValue, data.Control) {
	pid64, err := utils.ConvertFromIndex[int64](ctx, 0)
	if err != nil {
		return nil, utils.NewThrow(err)
	}
	if pid64 <= 0 {
		return data.NewStringValue("null"), nil
	}
	result, alive := probeProcess(int(pid64))
	if !alive {
		return data.NewStringValue("null"), nil
	}
	encoded, err := json.Marshal(result)
	if err != nil {
		return nil, utils.NewThrow(err)
	}
	return data.NewStringValue(string(encoded)), nil
}

type processKill struct{}

func (*processKill) GetName() string            { return "Loom\\Native\\processKill" }
func (*processKill) GetModifier() data.Modifier { return data.ModifierPublic }
func (*processKill) GetIsStatic() bool          { return true }
func (*processKill) GetReturnType() data.Types  { return data.NewBaseType("string") }
func (*processKill) GetParams() []data.GetValue {
	return []data.GetValue{
		node.NewParameter(nil, "pid", 0, nil, data.NewBaseType("int")),
	}
}
func (*processKill) GetVariables() []data.Variable {
	return []data.Variable{
		node.NewVariable(nil, "pid", 0, data.NewBaseType("int")),
	}
}
func (*processKill) Call(ctx data.Context) (data.GetValue, data.Control) {
	pid64, err := utils.ConvertFromIndex[int64](ctx, 0)
	if err != nil {
		return nil, utils.NewThrow(err)
	}
	if pid64 <= 0 {
		return nil, utils.NewThrowf("invalid pid")
	}
	err = killProcess(int(pid64))
	if err != nil {
		return nil, utils.NewThrow(err)
	}
	return data.NewStringValue(`{"ok":true}`), nil
}