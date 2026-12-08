// Package app wires the carpool CLI commands together.
package app

import (
	"bufio"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/url"
	"os"
	"os/signal"
	"sort"
	"strings"

	"github.com/anthropics/anthropic-sdk-go/v2"
	"github.com/spf13/cobra"
	"golang.org/x/term"

	"github.com/rajsaugata/carpool/cli/internal/agent"
	"github.com/rajsaugata/carpool/cli/internal/api"
	"github.com/rajsaugata/carpool/cli/internal/config"
)

// Version is set at build time with -ldflags "-X .../app.Version=...".
var Version = "dev"

// Exit codes.
const (
	ExitOK    = 0
	ExitAPI   = 1
	ExitUsage = 2
	ExitAuth  = 3
)

type globals struct {
	server  string
	profile string
	yes     bool
	dryRun  bool
	verbose bool
	model   string
	effort  string
}

var stdin = bufio.NewReader(os.Stdin)

func isTTY() bool { return term.IsTerminal(int(os.Stdin.Fd())) }

func readLine(prompt string) (string, error) {
	fmt.Fprint(os.Stderr, prompt)
	line, err := stdin.ReadString('\n')
	if err != nil && !(errors.Is(err, io.EOF) && line != "") {
		return "", err
	}
	return strings.TrimRight(line, "\r\n"), nil
}

func confirm(prompt string) bool {
	if !isTTY() {
		fmt.Fprintln(os.Stderr, prompt+" [no terminal to confirm; pass --yes to allow]")
		return false
	}
	ans, err := readLine(prompt + " [y/N] ")
	if err != nil {
		return false
	}
	ans = strings.ToLower(strings.TrimSpace(ans))
	return ans == "y" || ans == "yes"
}

func (g *globals) carpool() (*api.Client, config.Profile, error) {
	p, err := config.Resolve(g.profile, g.server)
	if err != nil {
		return nil, p, err
	}
	sp, err := config.SessionPath(g.profile)
	if err != nil {
		return nil, p, err
	}
	c, err := api.New(p.Server, sp)
	if err != nil {
		return nil, p, err
	}
	if g.verbose {
		c.Verbose = os.Stderr
	}
	if strings.HasPrefix(p.Server, "http://") && !isLocal(p.Server) {
		fmt.Fprintln(os.Stderr, "warning: talking to the server over plain HTTP; your login cookie is not encrypted")
	}
	return c, p, nil
}

func isLocal(server string) bool {
	u, err := url.Parse(server)
	if err != nil {
		return false
	}
	h := u.Hostname()
	return h == "localhost" || h == "127.0.0.1" || strings.HasPrefix(h, "192.168.") || strings.HasPrefix(h, "10.")
}

// NewRoot builds the command tree.
func NewRoot() *cobra.Command {
	g := &globals{}
	root := &cobra.Command{
		Use:   "carpool",
		Short: "Run KC Carpool from the terminal, in plain English or with direct API calls",
		Long: `carpool is a command-line agent for the KC Carpool admin.

Ask it what you want in plain English and it reads the live board and makes
the changes through the app's API. Anything that changes data or notifies
passengers is shown to you first and only runs when you answer y.

  carpool login
  carpool ask "who hasn't paid for last week?"
  carpool ask "generate next week and publish it"
  carpool                      (interactive chat)

Claude credentials: run "ant auth login", or set ANTHROPIC_API_KEY.`,
		SilenceUsage:  true,
		SilenceErrors: true,
		RunE: func(cmd *cobra.Command, args []string) error {
			if !isTTY() {
				return cmd.Help()
			}
			return runChat(cmd.Context(), g)
		},
	}
	f := root.PersistentFlags()
	f.StringVar(&g.server, "server", "", "carpool server URL (default from config, else "+config.DefaultServer+")")
	f.StringVar(&g.profile, "profile", envOr("CARPOOL_PROFILE", "default"), "config profile, e.g. prod or local")
	f.BoolVarP(&g.yes, "yes", "y", false, "run changes without asking for confirmation")
	f.BoolVar(&g.dryRun, "dry-run", false, "never send changes; show what would run")
	f.BoolVarP(&g.verbose, "verbose", "v", false, "log every API request to stderr")
	f.StringVar(&g.model, "model", "", "Claude model (default "+agent.DefaultModel+")")
	f.StringVar(&g.effort, "effort", "medium", "Claude effort: low, medium, high, xhigh, max")

	root.AddCommand(
		askCmd(g), chatCmd(g), loginCmd(g), logoutCmd(g), whoamiCmd(g),
		apiCmd(g), toolsCmd(), cronCmd(g), configCmd(g), versionCmd(),
	)
	return root
}

func envOr(k, def string) string {
	if v := os.Getenv(k); v != "" {
		return v
	}
	return def
}

func (g *globals) session() (*agent.Session, error) {
	c, p, err := g.carpool()
	if err != nil {
		return nil, err
	}
	model := g.model
	if model == "" {
		model = p.Model
	}
	if !c.HasSession() {
		fmt.Fprintln(os.Stderr, "note: not logged in; only public data is available (run: carpool login)")
	}
	switch g.effort {
	case "low", "medium", "high", "xhigh", "max":
	default:
		return nil, usageErr(fmt.Errorf("--effort must be low, medium, high, xhigh or max"))
	}
	// Zero-arg client: reads ANTHROPIC_API_KEY, or the profile from "ant auth login".
	claude := anthropic.NewClient()
	return agent.New(claude, c, agent.Options{
		Model:   model,
		Effort:  g.effort,
		Yes:     g.yes,
		DryRun:  g.dryRun,
		Out:     os.Stdout,
		Confirm: confirm,
		Verbose: g.verbose,
	}), nil
}

func askCmd(g *globals) *cobra.Command {
	return &cobra.Command{
		Use:   "ask <request...>",
		Short: "Ask the agent to do one thing, then exit",
		Example: `  carpool ask "show this week's board"
  carpool ask "decline all pending requests for Friday, reason: office closed"`,
		Args: cobra.MinimumNArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			s, err := g.session()
			if err != nil {
				return err
			}
			_, err = s.Ask(cmd.Context(), strings.Join(args, " "))
			return err
		},
	}
}

func chatCmd(g *globals) *cobra.Command {
	return &cobra.Command{
		Use:   "chat",
		Short: "Talk to the agent interactively (the default with no command)",
		RunE: func(cmd *cobra.Command, args []string) error {
			return runChat(cmd.Context(), g)
		},
	}
}

func runChat(ctx context.Context, g *globals) error {
	s, err := g.session()
	if err != nil {
		return err
	}
	fmt.Fprintln(os.Stderr, "carpool agent. Ask in plain English; type exit to quit.")
	for {
		line, err := readLine("\n> ")
		if errors.Is(err, io.EOF) {
			fmt.Fprintln(os.Stderr)
			return nil
		}
		if err != nil {
			return err
		}
		line = strings.TrimSpace(line)
		switch line {
		case "":
			continue
		case "exit", "quit", "q":
			return nil
		}
		if _, err := s.Ask(ctx, line); err != nil {
			fmt.Fprintln(os.Stderr, "error:", friendly(err))
		}
	}
}

func loginCmd(g *globals) *cobra.Command {
	return &cobra.Command{
		Use:   "login",
		Short: "Log in as the admin (password is asked, never passed as a flag)",
		RunE: func(cmd *cobra.Command, args []string) error {
			c, p, err := g.carpool()
			if err != nil {
				return err
			}
			pw := os.Getenv("CARPOOL_ADMIN_PASSWORD")
			if pw == "" {
				if !isTTY() {
					return usageErr(fmt.Errorf("no terminal to read the password; set CARPOOL_ADMIN_PASSWORD"))
				}
				fmt.Fprintf(os.Stderr, "Admin password for %s: ", p.Server)
				b, err := term.ReadPassword(int(os.Stdin.Fd()))
				fmt.Fprintln(os.Stderr)
				if err != nil {
					return err
				}
				pw = string(b)
			}
			res, err := c.Call("login", map[string]string{"password": pw}, nil)
			if err != nil {
				var e *api.Error
				if errors.As(err, &e) {
					return &exitError{code: ExitAuth, err: fmt.Errorf("login failed: %s", e.Message)}
				}
				return err
			}
			var r struct {
				AdminName string `json:"admin_name"`
			}
			_ = json.Unmarshal(res, &r)
			fmt.Printf("Logged in to %s as %s.\n", p.Server, nonEmpty(r.AdminName, "admin"))
			return nil
		},
	}
}

func logoutCmd(g *globals) *cobra.Command {
	return &cobra.Command{
		Use:   "logout",
		Short: "Log out and forget the saved session",
		RunE: func(cmd *cobra.Command, args []string) error {
			c, _, err := g.carpool()
			if err != nil {
				return err
			}
			if c.HasSession() {
				if _, err := c.Call("logout", nil, nil); err != nil && !api.IsAuth(err) {
					fmt.Fprintln(os.Stderr, "warning: server logout failed:", err)
				}
			}
			if err := c.ClearSession(); err != nil {
				return err
			}
			fmt.Println("Logged out.")
			return nil
		},
	}
}

func whoamiCmd(g *globals) *cobra.Command {
	return &cobra.Command{
		Use:   "whoami",
		Short: "Show the server and whether you are logged in",
		RunE: func(cmd *cobra.Command, args []string) error {
			c, p, err := g.carpool()
			if err != nil {
				return err
			}
			res, err := c.Call("admin_status", nil, nil)
			if err != nil {
				return err
			}
			var r struct {
				IsAdmin   bool   `json:"isAdmin"`
				AdminName string `json:"admin_name"`
			}
			_ = json.Unmarshal(res, &r)
			fmt.Printf("Server:  %s\nProfile: %s\n", p.Server, g.profile)
			if r.IsAdmin {
				fmt.Printf("Login:   admin %s\n", r.AdminName)
				return nil
			}
			fmt.Println("Login:   not logged in (run: carpool login)")
			return &exitError{code: ExitAuth, err: nil}
		},
	}
}

func apiCmd(g *globals) *cobra.Command {
	var data string
	cmd := &cobra.Command{
		Use:   "api <action>",
		Short: "Call any api.php action directly and print the JSON (no AI involved)",
		Example: `  carpool api admin_schedule
  carpool api request_assign --data '{"request_id": 42}'`,
		Args: cobra.ExactArgs(1),
		RunE: func(cmd *cobra.Command, args []string) error {
			c, _, err := g.carpool()
			if err != nil {
				return err
			}
			var body any
			if data != "" {
				if data == "-" {
					b, err := io.ReadAll(os.Stdin)
					if err != nil {
						return err
					}
					data = string(b)
				}
				if err := json.Unmarshal([]byte(data), &body); err != nil {
					return usageErr(fmt.Errorf("--data is not valid JSON: %w", err))
				}
			}
			if g.dryRun {
				fmt.Fprintf(os.Stderr, "(dry run) POST %s/api.php?action=%s %s\n", c.Server, args[0], data)
				return nil
			}
			res, err := c.Call(args[0], body, nil)
			if err != nil {
				return err
			}
			return printJSON(res)
		},
	}
	cmd.Flags().StringVarP(&data, "data", "d", "", "JSON body, or - to read it from stdin")
	return cmd
}

func toolsCmd() *cobra.Command {
	return &cobra.Command{
		Use:   "tools",
		Short: "List the carpool actions the agent can use",
		Run: func(cmd *cobra.Command, args []string) {
			for _, t := range agent.Tools {
				kind := "read "
				if t.Write {
					kind = "write"
				}
				fmt.Printf("%-30s %s  %s\n", t.Action, kind, t.Desc)
			}
			fmt.Printf("%-30s %s  %s\n", agent.RawToolName, "write", "Any other api.php action (always confirmed).")
		},
	}
}

var cronJobs = []string{
	"send_departure_reminders", "send_payment_reminders", "auto_finalize_days",
	"auto_resolve_tentative_seats", "refresh_movies", "refresh_reels",
}

func cronCmd(g *globals) *cobra.Command {
	cron := &cobra.Command{Use: "cron", Short: "Run the scheduled jobs that cron_config.php's secret unlocks"}
	cron.AddCommand(&cobra.Command{
		Use:       "run <job>",
		Short:     "Run one scheduled job now (for Task Scheduler or cron)",
		Long:      "Jobs: " + strings.Join(cronJobs, ", ") + "\nThe secret comes from CARPOOL_CRON_SECRET or 'carpool config set cron_secret ...'.",
		Args:      cobra.ExactArgs(1),
		ValidArgs: cronJobs,
		RunE: func(cmd *cobra.Command, args []string) error {
			job := args[0]
			ok := false
			for _, j := range cronJobs {
				ok = ok || j == job
			}
			if !ok {
				return usageErr(fmt.Errorf("unknown job %q; one of: %s", job, strings.Join(cronJobs, ", ")))
			}
			c, p, err := g.carpool()
			if err != nil {
				return err
			}
			if p.CronSecret == "" {
				return usageErr(fmt.Errorf("no cron secret: set CARPOOL_CRON_SECRET or run carpool config set cron_secret <secret>"))
			}
			if g.dryRun {
				fmt.Fprintf(os.Stderr, "(dry run) would run %s on %s\n", job, p.Server)
				return nil
			}
			res, err := c.Call(job, nil, url.Values{"secret": {p.CronSecret}})
			if err != nil {
				return err
			}
			return printJSON(res)
		},
	})
	return cron
}

func configCmd(g *globals) *cobra.Command {
	cfg := &cobra.Command{Use: "config", Short: "Show or change saved settings (per --profile)"}
	keys := []string{"server", "cron_secret", "model"}
	cfg.AddCommand(&cobra.Command{
		Use:   "set <key> <value>",
		Short: "Save a setting: " + strings.Join(keys, ", "),
		Args:  cobra.ExactArgs(2),
		RunE: func(cmd *cobra.Command, args []string) error {
			f, err := config.Load()
			if err != nil {
				return err
			}
			p := f.Profiles[g.profile]
			switch args[0] {
			case "server":
				p.Server = strings.TrimRight(args[1], "/")
			case "cron_secret":
				p.CronSecret = args[1]
			case "model":
				p.Model = args[1]
			default:
				return usageErr(fmt.Errorf("unknown key %q; one of: %s", args[0], strings.Join(keys, ", ")))
			}
			f.Profiles[g.profile] = p
			if err := f.Save(); err != nil {
				return err
			}
			fmt.Printf("Saved %s for profile %s.\n", args[0], g.profile)
			return nil
		},
	})
	cfg.AddCommand(&cobra.Command{
		Use:   "show",
		Short: "Show all profiles (secrets masked)",
		RunE: func(cmd *cobra.Command, args []string) error {
			f, err := config.Load()
			if err != nil {
				return err
			}
			dir, _ := config.Dir()
			fmt.Println("Config folder:", dir)
			names := make([]string, 0, len(f.Profiles))
			for n := range f.Profiles {
				names = append(names, n)
			}
			sort.Strings(names)
			for _, n := range names {
				p := f.Profiles[n]
				secret := ""
				if p.CronSecret != "" {
					secret = "(set)"
				}
				fmt.Printf("[%s] server=%s model=%s cron_secret=%s\n", n, p.Server, p.Model, secret)
			}
			return nil
		},
	})
	return cfg
}

func versionCmd() *cobra.Command {
	return &cobra.Command{
		Use:   "version",
		Short: "Print the CLI version",
		Run:   func(cmd *cobra.Command, args []string) { fmt.Println("carpool", Version) },
	}
}

func printJSON(raw json.RawMessage) error {
	var v any
	if err := json.Unmarshal(raw, &v); err != nil {
		_, err = os.Stdout.Write(raw)
		return err
	}
	enc := json.NewEncoder(os.Stdout)
	enc.SetIndent("", "  ")
	enc.SetEscapeHTML(false)
	return enc.Encode(v)
}

func nonEmpty(s, def string) string {
	if s == "" {
		return def
	}
	return s
}

type exitError struct {
	code int
	err  error
}

func (e *exitError) Error() string {
	if e.err == nil {
		return ""
	}
	return e.err.Error()
}

func usageErr(err error) error { return &exitError{code: ExitUsage, err: err} }

func friendly(err error) string {
	var apiErr *anthropic.Error
	if errors.As(err, &apiErr) {
		switch apiErr.StatusCode {
		case 401:
			return "Claude API rejected the credentials. Run \"ant auth login\" or set ANTHROPIC_API_KEY."
		case 429:
			return "Claude API rate limit hit; wait a moment and try again."
		}
		return fmt.Sprintf("Claude API error (HTTP %d): %s", apiErr.StatusCode, apiErr.Error())
	}
	if api.IsAuth(err) {
		return api.ErrNotLoggedIn.Error()
	}
	return err.Error()
}

// Execute runs the CLI and returns the process exit code.
func Execute() int {
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt)
	defer stop()
	root := NewRoot()
	err := root.ExecuteContext(ctx)
	if err == nil {
		return ExitOK
	}
	var ee *exitError
	if errors.As(err, &ee) {
		if ee.err != nil {
			fmt.Fprintln(os.Stderr, "error:", ee.err)
		}
		return ee.code
	}
	fmt.Fprintln(os.Stderr, "error:", friendly(err))
	if api.IsAuth(err) {
		return ExitAuth
	}
	if strings.Contains(err.Error(), "unknown command") || strings.Contains(err.Error(), "accepts") || strings.Contains(err.Error(), "requires at least") {
		return ExitUsage
	}
	return ExitAPI
}
