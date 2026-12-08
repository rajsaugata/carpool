// Package agent runs a Claude tool-use loop over the carpool API.
package agent

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"sort"
	"strings"
	"time"

	"github.com/anthropics/anthropic-sdk-go/v2"

	"github.com/rajsaugata/carpool/cli/internal/api"
)

// DefaultModel is the Claude model the agent uses unless --model says otherwise.
const DefaultModel = "claude-opus-5-5"

// maxToolResult caps one tool result sent back to the model, in bytes.
const maxToolResult = 120_000

const systemPrompt = `You are the operations assistant for KC Carpool (also called SMARTY), a small office carpool run by one admin. You work from the admin's terminal and act on the live app through tools that call its API.

How the carpool works:
- The board is a list of days. Each day has two legs: kc (morning, K to C) and ck (evening, C to K), each with a departure time like "8:30 AM".
- A day starts as a draft and is invisible to passengers until published. A leg's roster can be finalized (locked) and a leg can be cancelled.
- Passengers have accounts (users) and request seats; the admin assigns or declines requests. A seat (passenger row) has a rate in rupees and a paid flag. Passengers can submit payments for review.
- Ids matter: look them up with admin_schedule, admin_request_history and the other read tools before acting. Never guess an id.

How to work:
- Read before you write. For anything about specific days, call admin_schedule with from/to to keep the response small.
- Tools that change data or notify passengers ask the admin to confirm before running. If the admin declines, do not retry the same call; ask what they want instead.
- Do several related changes in one go when the request clearly asks for them (for example "decline all pending requests for Friday").
- If a tool says the session expired or login is required, stop and tell the admin to run: carpool login
- Use carpool_api only for actions that have no dedicated tool.
- Reply in short plain text suited to a terminal: lead with the answer or what you changed, use simple lists or aligned columns for several items, and use rupees (Rs) for money. No markdown headings.`

// Options configure a session.
type Options struct {
	Model    string
	Effort   string // low | medium | high | xhigh | max
	Yes      bool   // run write actions without asking
	DryRun   bool   // never run write actions
	Out      io.Writer
	Confirm  func(prompt string) bool
	Verbose  bool
	Now      func() time.Time
	MaxTurns int
}

// Session is one conversation with the agent (kept across REPL turns).
type Session struct {
	client   anthropic.Client
	api      *api.Client
	opts     Options
	tools    []anthropic.BetaToolUnionParam
	messages []anthropic.BetaMessageParam
}

// New builds a session. claude is the Anthropic client; carpool talks to api.php.
func New(claude anthropic.Client, carpool *api.Client, opts Options) *Session {
	if opts.Model == "" {
		opts.Model = DefaultModel
	}
	if opts.Effort == "" {
		opts.Effort = "medium"
	}
	if opts.Now == nil {
		opts.Now = time.Now
	}
	if opts.MaxTurns == 0 {
		opts.MaxTurns = 40
	}
	return &Session{client: claude, api: carpool, opts: opts, tools: buildToolParams()}
}

func schemaFor(p Param) map[string]any {
	s := map[string]any{"description": p.Desc}
	switch p.Type {
	case "integer_array":
		s["type"] = "array"
		s["items"] = map[string]any{"type": "integer"}
	case "object":
		s["type"] = "object"
	default:
		s["type"] = p.Type
	}
	if len(p.Enum) > 0 {
		s["enum"] = p.Enum
	}
	return s
}

func buildToolParams() []anthropic.BetaToolUnionParam {
	out := make([]anthropic.BetaToolUnionParam, 0, len(Tools)+1)
	for _, t := range Tools {
		props := map[string]any{}
		var req []string
		for _, p := range t.Params {
			props[p.Name] = schemaFor(p)
			if p.Required {
				req = append(req, p.Name)
			}
		}
		if t.DateFilter {
			props["from"] = map[string]any{"type": "string", "description": "Only include days on or after this date (YYYY-MM-DD). Filtered by the CLI, not the server."}
			props["to"] = map[string]any{"type": "string", "description": "Only include days on or before this date (YYYY-MM-DD)."}
		}
		desc := t.Desc
		if t.Write {
			desc += " Changes live data; the admin is asked to confirm."
		}
		tp := anthropic.BetaToolParam{
			Name:        t.Action,
			Description: anthropic.String(desc),
			InputSchema: anthropic.BetaToolInputSchemaParam{Properties: props, Required: req},
		}
		out = append(out, anthropic.BetaToolUnionParam{OfTool: &tp})
	}
	raw := anthropic.BetaToolParam{
		Name:        RawToolName,
		Description: anthropic.String("Call any other carpool api.php action by name with a JSON body, for actions without a dedicated tool. Always asks the admin to confirm. Login and password actions are not allowed."),
		InputSchema: anthropic.BetaToolInputSchemaParam{
			Properties: map[string]any{
				"action": map[string]any{"type": "string", "description": "api.php action name, e.g. admin_engagement_summary."},
				"body":   map[string]any{"type": "object", "description": "JSON body fields the action reads. Omit or {} for none."},
			},
			Required: []string{"action"},
		},
	}
	out = append(out, anthropic.BetaToolUnionParam{OfTool: &raw})
	return out
}

// Ask sends one user message and runs tools until Claude is done.
// It returns Claude's final text.
func (s *Session) Ask(ctx context.Context, prompt string) (string, error) {
	now := s.opts.Now()
	// The date goes in the user turn, not the system prompt, so the cached
	// system prompt and tools stay byte-identical between runs.
	text := fmt.Sprintf("[Today is %s, %s.]\n\n%s", now.Format("Monday"), now.Format("2006-01-02 15:04"), prompt)
	s.messages = append(s.messages, anthropic.NewBetaUserMessage(anthropic.NewBetaTextBlock(text)))

	var final strings.Builder
	for turn := 0; turn < s.opts.MaxTurns; turn++ {
		resp, err := s.client.Beta.Messages.New(ctx, anthropic.BetaMessageNewParams{
			Model:     anthropic.Model(s.opts.Model),
			MaxTokens: 16000,
			System: []anthropic.BetaTextBlockParam{{
				Text:         systemPrompt,
				CacheControl: anthropic.NewBetaCacheControlEphemeralParam(),
			}},
			Tools:        s.tools,
			Messages:     s.messages,
			OutputConfig: anthropic.BetaOutputConfigParam{Effort: anthropic.BetaOutputConfigEffort(s.opts.Effort)},
			// Server-side fallback: if a request is declined by a safety
			// classifier, the API re-serves it on a fallback model.
			Fallbacks: anthropic.BetaFallbacksParamOfDefault(),
			Betas:     []anthropic.AnthropicBeta{anthropic.AnthropicBetaServerSideFallback2026_07_01},
		})
		if err != nil {
			return final.String(), err
		}
		// Keep the assistant turn exactly as returned (thinking blocks included).
		s.messages = append(s.messages, resp.ToParam())

		var results []anthropic.BetaContentBlockParamUnion
		for _, block := range resp.Content {
			switch b := block.AsAny().(type) {
			case anthropic.BetaTextBlock:
				if strings.TrimSpace(b.Text) != "" {
					fmt.Fprintln(s.opts.Out, strings.TrimSpace(b.Text))
					final.WriteString(b.Text)
				}
			case anthropic.BetaToolUseBlock:
				out, isErr := s.runTool(b.Name, b.JSON.Input.Raw())
				results = append(results, anthropic.NewBetaToolResultBlock(b.ID, out, isErr))
			}
		}

		switch resp.StopReason {
		case anthropic.BetaStopReasonToolUse:
			// All results for this turn go back in one user message.
			s.messages = append(s.messages, anthropic.NewBetaUserMessage(results...))
			continue
		case anthropic.BetaStopReasonRefusal:
			return final.String(), fmt.Errorf("Claude declined this request")
		case anthropic.BetaStopReasonMaxTokens:
			return final.String(), fmt.Errorf("reply was cut off at the token limit")
		default:
			return final.String(), nil
		}
	}
	return final.String(), fmt.Errorf("stopped after %d tool rounds", s.opts.MaxTurns)
}

// runTool executes one tool call and returns (result text, isError).
func (s *Session) runTool(name, rawInput string) (string, bool) {
	var input map[string]any
	if strings.TrimSpace(rawInput) != "" {
		if err := json.Unmarshal([]byte(rawInput), &input); err != nil {
			return "INVALID_JSON: tool input was not valid JSON: " + err.Error(), true
		}
	}
	if input == nil {
		input = map[string]any{}
	}

	action := name
	write := true
	var tool Tool
	if name == RawToolName {
		a, _ := input["action"].(string)
		if a == "" {
			return "carpool_api needs an action name.", true
		}
		if blockedRaw[a] {
			return fmt.Sprintf("The action %q is not allowed from the agent. The admin can run it in the app.", a), true
		}
		if t, ok := findTool(a); ok {
			return fmt.Sprintf("Use the %s tool instead of carpool_api.", t.Action), true
		}
		action = a
		body, _ := input["body"].(map[string]any)
		input = body
		if input == nil {
			input = map[string]any{}
		}
	} else {
		t, ok := findTool(name)
		if !ok {
			return "Unknown tool " + name, true
		}
		tool = t
		write = t.Write
		if err := validate(t, input); err != nil {
			return err.Error(), true
		}
	}

	var from, to string
	if tool.DateFilter {
		from, _ = input["from"].(string)
		to, _ = input["to"].(string)
		delete(input, "from")
		delete(input, "to")
	}

	summary := describe(action, input)
	if write {
		if s.opts.DryRun {
			fmt.Fprintf(s.opts.Out, "  (dry run) would run %s\n", summary)
			return "Dry run: this action was NOT sent to the server. Tell the admin what would have happened.", false
		}
		if !s.opts.Yes {
			if s.opts.Confirm == nil || !s.opts.Confirm(fmt.Sprintf("  Run %s?", summary)) {
				return "The admin declined this action. It was not run.", true
			}
		}
	}
	if s.opts.Verbose || write {
		fmt.Fprintf(s.opts.Out, "  -> %s\n", summary)
	}

	res, err := s.api.Call(action, input, nil)
	if err != nil {
		if api.IsAuth(err) {
			return "Login required or session expired. Tell the admin to run: carpool login", true
		}
		return err.Error(), true
	}
	if from != "" || to != "" {
		res = filterDays(res, from, to)
	}
	out := string(res)
	if len(out) > maxToolResult {
		out = out[:maxToolResult] + fmt.Sprintf("\n[truncated: response was %d bytes; ask for a narrower date range]", len(res))
	}
	return out, false
}

// validate checks required fields and basic types before anything is sent.
func validate(t Tool, in map[string]any) error {
	known := map[string]Param{}
	for _, p := range t.Params {
		known[p.Name] = p
		v, ok := in[p.Name]
		if !ok || v == nil {
			if p.Required {
				return fmt.Errorf("missing required field %q for %s", p.Name, t.Action)
			}
			continue
		}
		switch p.Type {
		case "integer":
			f, ok := v.(float64)
			if !ok || f != float64(int64(f)) {
				return fmt.Errorf("%s.%s must be an integer", t.Action, p.Name)
			}
		case "number":
			if _, ok := v.(float64); !ok {
				return fmt.Errorf("%s.%s must be a number", t.Action, p.Name)
			}
		case "boolean":
			if _, ok := v.(bool); !ok {
				return fmt.Errorf("%s.%s must be true or false", t.Action, p.Name)
			}
		case "string":
			sv, ok := v.(string)
			if !ok {
				return fmt.Errorf("%s.%s must be a string", t.Action, p.Name)
			}
			if len(p.Enum) > 0 && !contains(p.Enum, sv) {
				return fmt.Errorf("%s.%s must be one of %s", t.Action, p.Name, strings.Join(p.Enum, ", "))
			}
		case "integer_array":
			arr, ok := v.([]any)
			if !ok {
				return fmt.Errorf("%s.%s must be a list of integers", t.Action, p.Name)
			}
			for _, x := range arr {
				if _, ok := x.(float64); !ok {
					return fmt.Errorf("%s.%s must be a list of integers", t.Action, p.Name)
				}
			}
		case "object":
			if _, ok := v.(map[string]any); !ok {
				return fmt.Errorf("%s.%s must be an object", t.Action, p.Name)
			}
		}
	}
	for k := range in {
		if _, ok := known[k]; !ok && !(t.DateFilter && (k == "from" || k == "to")) {
			return fmt.Errorf("%s does not take a %q field", t.Action, k)
		}
	}
	return nil
}

func contains(list []string, s string) bool {
	for _, x := range list {
		if x == s {
			return true
		}
	}
	return false
}

// describe renders an action and its body on one line, keys sorted.
func describe(action string, in map[string]any) string {
	if len(in) == 0 {
		return action
	}
	keys := make([]string, 0, len(in))
	for k := range in {
		keys = append(keys, k)
	}
	sort.Strings(keys)
	parts := make([]string, 0, len(keys))
	for _, k := range keys {
		b, _ := json.Marshal(in[k])
		parts = append(parts, k+"="+string(b))
	}
	return action + " " + strings.Join(parts, " ")
}

// filterDays trims "days" and "collection.byDate" to dates within [from, to].
func filterDays(raw json.RawMessage, from, to string) json.RawMessage {
	var doc map[string]any
	if json.Unmarshal(raw, &doc) != nil {
		return raw
	}
	keep := func(item any) bool {
		m, ok := item.(map[string]any)
		if !ok {
			return true
		}
		d, _ := m["date"].(string)
		if d == "" {
			return true
		}
		if from != "" && d < from {
			return false
		}
		if to != "" && d > to {
			return false
		}
		return true
	}
	filter := func(v any) any {
		arr, ok := v.([]any)
		if !ok {
			return v
		}
		out := make([]any, 0, len(arr))
		for _, x := range arr {
			if keep(x) {
				out = append(out, x)
			}
		}
		return out
	}
	if v, ok := doc["days"]; ok {
		doc["days"] = filter(v)
	}
	if c, ok := doc["collection"].(map[string]any); ok {
		if v, ok := c["byDate"]; ok {
			c["byDate"] = filter(v)
		}
	}
	b, err := json.Marshal(doc)
	if err != nil {
		return raw
	}
	return b
}
