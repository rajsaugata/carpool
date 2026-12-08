// Package api is a small client for the carpool app's api.php endpoint.
//
// Every action is POST <server>/api.php?action=<name> with a JSON body, and
// the server answers JSON. Errors come back as {"error": "..."} with a 4xx/5xx
// status. Login state is a PHP session cookie, which this client saves to
// disk so later commands reuse it.
package api

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"time"
)

// Error is a failed API call.
type Error struct {
	Action  string
	Status  int
	Message string
}

func (e *Error) Error() string {
	return fmt.Sprintf("%s: %s (HTTP %d)", e.Action, e.Message, e.Status)
}

// ErrNotLoggedIn is wrapped by errors for HTTP 401 answers.
var ErrNotLoggedIn = errors.New("not logged in or session expired (run: carpool login)")

// IsAuth reports whether err means the session is missing or expired.
func IsAuth(err error) bool {
	var e *Error
	return errors.Is(err, ErrNotLoggedIn) || (errors.As(err, &e) && e.Status == http.StatusUnauthorized)
}

// Client talks to one carpool server.
type Client struct {
	Server      string // e.g. https://smartyonline.in/carpool
	SessionFile string // where cookies are persisted; empty = memory only
	HTTP        *http.Client
	Verbose     io.Writer // request log, or nil

	cookies map[string]string
}

// New builds a client and loads any saved session.
func New(server, sessionFile string) (*Client, error) {
	c := &Client{
		Server:      strings.TrimRight(server, "/"),
		SessionFile: sessionFile,
		HTTP:        &http.Client{Timeout: 60 * time.Second},
		cookies:     map[string]string{},
	}
	if sessionFile != "" {
		b, err := os.ReadFile(sessionFile)
		if err == nil {
			_ = json.Unmarshal(b, &c.cookies)
		} else if !errors.Is(err, os.ErrNotExist) {
			return nil, err
		}
	}
	return c, nil
}

// HasSession reports whether a session cookie is saved.
func (c *Client) HasSession() bool { return len(c.cookies) > 0 }

// ClearSession forgets the saved cookies (local logout).
func (c *Client) ClearSession() error {
	c.cookies = map[string]string{}
	if c.SessionFile == "" {
		return nil
	}
	err := os.Remove(c.SessionFile)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	return err
}

func (c *Client) saveCookies() error {
	if c.SessionFile == "" {
		return nil
	}
	if len(c.cookies) == 0 {
		return c.ClearSession()
	}
	if err := os.MkdirAll(filepath.Dir(c.SessionFile), 0o700); err != nil {
		return err
	}
	b, _ := json.Marshal(c.cookies)
	return os.WriteFile(c.SessionFile, b, 0o600)
}

// Call runs one action. body may be nil. query adds extra URL parameters
// (used for the cron ?secret=). It returns the raw JSON response.
func (c *Client) Call(action string, body any, query url.Values) (json.RawMessage, error) {
	q := url.Values{}
	for k, v := range query {
		q[k] = v
	}
	q.Set("action", action)
	u := c.Server + "/api.php?" + q.Encode()

	var payload []byte
	if body == nil {
		payload = []byte("{}")
	} else {
		var err error
		if payload, err = json.Marshal(body); err != nil {
			return nil, err
		}
	}
	req, err := http.NewRequest(http.MethodPost, u, bytes.NewReader(payload))
	if err != nil {
		return nil, err
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "carpool-cli")
	// Cookies are sent by hand rather than through a cookie jar: the server
	// marks its session cookie Secure, and a jar would then refuse to send
	// it to a plain-HTTP LAN install of the same app.
	for name, val := range c.cookies {
		req.AddCookie(&http.Cookie{Name: name, Value: val})
	}

	start := time.Now()
	resp, err := c.HTTP.Do(req)
	if err != nil {
		return nil, fmt.Errorf("%s: %w", action, err)
	}
	defer resp.Body.Close()
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 32<<20))
	if err != nil {
		return nil, fmt.Errorf("%s: reading response: %w", action, err)
	}
	if c.Verbose != nil {
		fmt.Fprintf(c.Verbose, "[api] %s -> %d (%d bytes, %s)\n", action, resp.StatusCode, len(raw), time.Since(start).Round(time.Millisecond))
	}

	changed := false
	for _, ck := range resp.Cookies() {
		if ck.MaxAge < 0 || ck.Value == "" || ck.Value == "deleted" {
			if _, ok := c.cookies[ck.Name]; ok {
				delete(c.cookies, ck.Name)
				changed = true
			}
			continue
		}
		if c.cookies[ck.Name] != ck.Value {
			c.cookies[ck.Name] = ck.Value
			changed = true
		}
	}
	if changed {
		if err := c.saveCookies(); err != nil {
			return nil, fmt.Errorf("saving session: %w", err)
		}
	}

	if resp.StatusCode >= 400 {
		msg := strings.TrimSpace(string(raw))
		var e struct {
			Error string `json:"error"`
		}
		if json.Unmarshal(raw, &e) == nil && e.Error != "" {
			msg = e.Error
		}
		if len(msg) > 500 {
			msg = msg[:500] + "..."
		}
		apiErr := &Error{Action: action, Status: resp.StatusCode, Message: msg}
		if resp.StatusCode == http.StatusUnauthorized {
			return nil, fmt.Errorf("%w: %w", ErrNotLoggedIn, apiErr)
		}
		return nil, apiErr
	}
	if !json.Valid(raw) {
		snippet := string(raw)
		if len(snippet) > 300 {
			snippet = snippet[:300] + "..."
		}
		return nil, fmt.Errorf("%s: server did not return JSON (is --server right?): %q", action, snippet)
	}
	return raw, nil
}
