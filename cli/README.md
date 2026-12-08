# carpool CLI agent

`carpool` runs the KC Carpool admin work from a terminal. Ask in plain English;
Claude reads the live board through `api.php` and makes the changes. Anything
that changes data or notifies passengers is printed first and runs only when
you answer `y`.

```
carpool login
carpool ask "show this week's board"
carpool ask "who still owes money for December?"
carpool ask "generate next week from Monday, then publish it"
carpool ask "decline all pending requests for Friday, reason: office closed"
carpool                       # interactive chat
```

## Install

Download `carpool.exe` (Windows) or the binary for your OS from the
repository's Releases page and put it on your `PATH`. Or, with Go 1.26+:

```
go install github.com/rajsaugata/carpool/cli/cmd/carpool@latest
```

## Set up

1. Claude credentials: run `ant auth login` (browser sign-in to a Claude
   Console account), or set `ANTHROPIC_API_KEY`.
2. Point at your install (production is the default):
   `carpool config set server https://smartyonline.in/carpool`
   For the XAMPP copy on your PC use another profile:
   `carpool --profile local config set server http://localhost/xampp/carpool`
3. `carpool login` asks for the admin password and saves the session cookie
   in your user config folder (`%APPDATA%\carpool` on Windows), readable only
   by you. The server signs everyone out whenever its files change, so after
   a deploy run `carpool login` again.

## Commands

| Command | What it does |
| --- | --- |
| `carpool` / `carpool chat` | Interactive agent; keeps context between questions |
| `carpool ask "<request>"` | One request, then exit |
| `carpool login` / `logout` / `whoami` | Admin session |
| `carpool api <action> [-d JSON]` | Call any `api.php` action directly, print JSON (no AI) |
| `carpool tools` | List the actions the agent can use, read or write |
| `carpool cron run <job>` | Run a scheduled job with the cron secret (`CARPOOL_CRON_SECRET`) |
| `carpool config set <server\|cron_secret\|model> <value>` / `config show` | Saved settings per `--profile` |

Global flags: `--profile`, `--server`, `--yes` (run changes without asking),
`--dry-run` (never send changes), `--verbose`, `--model` (default
`claude-opus-5-5`), `--effort` (default `medium`).

Exit codes: 0 ok, 1 API or Claude error, 2 usage error, 3 not logged in.

## How the agent is safe to use

- About 50 carpool actions are exposed as typed tools. Read tools run freely;
  write tools always ask first unless you pass `--yes`.
- Tool inputs are checked (types, required fields, allowed values) before
  anything is sent.
- The agent cannot log in, log out or change passwords. Other `api.php`
  actions are reachable only through `carpool_api`, which always asks.
- `--dry-run` shows every change the agent would make without sending any.

## Development

```
cd cli
go test ./...
go build -o carpool ./cmd/carpool
```

Code layout: `internal/api` (api.php client and session cookie),
`internal/agent` (tool list and the Claude tool-use loop),
`internal/app` (commands), `internal/config` (profiles).
