package agent

import (
	"bytes"
	"context"
	"encoding/json"
	"io"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/anthropics/anthropic-sdk-go/v2"
	"github.com/anthropics/anthropic-sdk-go/v2/option"

	"github.com/rajsaugata/carpool/cli/internal/api"
)

// fakeCarpool records the actions it receives.
type fakeCarpool struct {
	calls  []string
	bodies []map[string]any
}

func (f *fakeCarpool) handler(w http.ResponseWriter, r *http.Request) {
	a := r.URL.Query().Get("action")
	var body map[string]any
	b, _ := io.ReadAll(r.Body)
	_ = json.Unmarshal(b, &body)
	f.calls = append(f.calls, a)
	f.bodies = append(f.bodies, body)
	switch a {
	case "admin_schedule":
		w.Write([]byte(`{"days":[{"id":1,"date":"2026-12-01"},{"id":2,"date":"2026-12-08"},{"id":3,"date":"2026-12-20"}],"collection":{"byDate":[{"date":"2026-12-01"},{"date":"2026-12-08"}]}}`))
	default:
		w.Write([]byte(`{"ok":true}`))
	}
}

// fakeClaude replays canned Messages API responses and records requests.
type fakeClaude struct {
	replies  []string
	requests []map[string]any
}

func (f *fakeClaude) handler(w http.ResponseWriter, r *http.Request) {
	var req map[string]any
	b, _ := io.ReadAll(r.Body)
	_ = json.Unmarshal(b, &req)
	f.requests = append(f.requests, req)
	w.Header().Set("Content-Type", "application/json")
	w.Write([]byte(f.replies[len(f.requests)-1]))
}

func msg(stop string, content string) string {
	return `{"id":"msg_x","type":"message","role":"assistant","model":"claude-opus-5-5","content":` + content + `,"stop_reason":"` + stop + `","usage":{"input_tokens":1,"output_tokens":1}}`
}

func setup(t *testing.T, replies []string, confirm func(string) bool) (*Session, *fakeCarpool, *fakeClaude, *bytes.Buffer) {
	t.Helper()
	cp := &fakeCarpool{}
	cps := httptest.NewServer(http.HandlerFunc(cp.handler))
	t.Cleanup(cps.Close)
	cl := &fakeClaude{replies: replies}
	cls := httptest.NewServer(http.HandlerFunc(cl.handler))
	t.Cleanup(cls.Close)

	apiClient, _ := api.New(cps.URL, "")
	claude := anthropic.NewClient(option.WithBaseURL(cls.URL), option.WithAPIKey("test"), option.WithMaxRetries(0))
	out := &bytes.Buffer{}
	s := New(claude, apiClient, Options{
		Out:     out,
		Confirm: confirm,
		Now:     func() time.Time { return time.Date(2026, 12, 8, 9, 0, 0, 0, time.UTC) },
	})
	return s, cp, cl, out
}

func TestReadThenConfirmedWrite(t *testing.T) {
	replies := []string{
		msg("tool_use", `[{"type":"tool_use","id":"t1","name":"admin_schedule","input":{"from":"2026-12-07","to":"2026-12-13"}}]`),
		msg("tool_use", `[{"type":"tool_use","id":"t2","name":"request_assign","input":{"request_id":42}}]`),
		msg("end_turn", `[{"type":"text","text":"Assigned request 42."}]`),
	}
	var asked []string
	s, cp, cl, out := setup(t, replies, func(p string) bool { asked = append(asked, p); return true })

	text, err := s.Ask(context.Background(), "assign request 42")
	if err != nil {
		t.Fatal(err)
	}
	if text != "Assigned request 42." || !strings.Contains(out.String(), "Assigned request 42.") {
		t.Fatalf("final text %q / out %q", text, out.String())
	}
	if got := strings.Join(cp.calls, ","); got != "admin_schedule,request_assign" {
		t.Fatalf("carpool calls %s", got)
	}
	if _, ok := cp.bodies[0]["from"]; ok {
		t.Fatal("from/to must not be sent to the server")
	}
	if len(asked) != 1 || !strings.Contains(asked[0], "request_assign request_id=42") {
		t.Fatalf("confirm prompts %v", asked)
	}

	// Request 1 carries the date, the model, effort and the fallback opt-in.
	r0 := cl.requests[0]
	if r0["model"] != DefaultModel {
		t.Fatalf("model %v", r0["model"])
	}
	if r0["fallbacks"] != "default" {
		t.Fatalf("fallbacks %v", r0["fallbacks"])
	}
	if oc, _ := r0["output_config"].(map[string]any); oc["effort"] != "medium" {
		t.Fatalf("effort %v", r0["output_config"])
	}
	first, _ := json.Marshal(r0["messages"])
	if !strings.Contains(string(first), "2026-12-08") {
		t.Fatal("date missing from user turn")
	}

	// The filtered schedule went back as the tool result: only Dec 8 survives.
	second, _ := json.Marshal(cl.requests[1]["messages"])
	if !strings.Contains(string(second), `2026-12-08`) || strings.Contains(string(second), `2026-12-20`) || strings.Contains(string(second), `2026-12-01`) {
		t.Fatalf("schedule not filtered: %s", second)
	}
}

func TestDeclinedWriteIsNotSent(t *testing.T) {
	replies := []string{
		msg("tool_use", `[{"type":"tool_use","id":"t1","name":"delete_day","input":{"id":2}}]`),
		msg("end_turn", `[{"type":"text","text":"OK, left it."}]`),
	}
	s, cp, cl, _ := setup(t, replies, func(string) bool { return false })
	if _, err := s.Ask(context.Background(), "delete tuesday"); err != nil {
		t.Fatal(err)
	}
	if len(cp.calls) != 0 {
		t.Fatalf("declined action was sent: %v", cp.calls)
	}
	b, _ := json.Marshal(cl.requests[1]["messages"])
	if !strings.Contains(string(b), "declined") || !strings.Contains(string(b), `"is_error":true`) {
		t.Fatalf("decline not reported: %s", b)
	}
}

func TestValidationAndRawGuards(t *testing.T) {
	replies := []string{
		msg("tool_use", `[`+
			`{"type":"tool_use","id":"a","name":"update_day_time","input":{"id":1,"leg":"noon","time":"9:00 AM"}},`+
			`{"type":"tool_use","id":"b","name":"carpool_api","input":{"action":"login","body":{"password":"x"}}},`+
			`{"type":"tool_use","id":"c","name":"carpool_api","input":{"action":"delete_day","body":{"id":1}}}`+
			`]`),
		msg("end_turn", `[{"type":"text","text":"done"}]`),
	}
	s, cp, cl, _ := setup(t, replies, func(string) bool { return true })
	if _, err := s.Ask(context.Background(), "x"); err != nil {
		t.Fatal(err)
	}
	if len(cp.calls) != 0 {
		t.Fatalf("nothing should reach the server: %v", cp.calls)
	}
	b, _ := json.Marshal(cl.requests[1]["messages"])
	for _, want := range []string{"must be one of kc, ck", "not allowed from the agent", "Use the delete_day tool"} {
		if !strings.Contains(string(b), want) {
			t.Fatalf("missing %q in %s", want, b)
		}
	}
	// All three results come back in one user message.
	msgs := cl.requests[1]["messages"].([]any)
	last := msgs[len(msgs)-1].(map[string]any)
	if n := len(last["content"].([]any)); n != 3 {
		t.Fatalf("want 3 tool results in one message, got %d", n)
	}
}

func TestDryRun(t *testing.T) {
	replies := []string{
		msg("tool_use", `[{"type":"tool_use","id":"t1","name":"publish_all_draft","input":{}}]`),
		msg("end_turn", `[{"type":"text","text":"Would publish."}]`),
	}
	s, cp, _, out := setup(t, replies, nil)
	s.opts.DryRun = true
	if _, err := s.Ask(context.Background(), "publish"); err != nil {
		t.Fatal(err)
	}
	if len(cp.calls) != 0 || !strings.Contains(out.String(), "(dry run)") {
		t.Fatalf("dry run sent %v / %s", cp.calls, out)
	}
}

func TestToolSchemasAreValid(t *testing.T) {
	seen := map[string]bool{}
	for _, tp := range buildToolParams() {
		name := tp.OfTool.Name
		if seen[name] {
			t.Fatalf("duplicate tool %s", name)
		}
		seen[name] = true
		if _, err := json.Marshal(tp); err != nil {
			t.Fatalf("%s: %v", name, err)
		}
	}
}
