package api

import (
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"net/http/httptest"
	"path/filepath"
	"testing"
)

func fakeServer(t *testing.T) *httptest.Server {
	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		var body map[string]any
		b, _ := io.ReadAll(r.Body)
		_ = json.Unmarshal(b, &body)
		switch r.URL.Query().Get("action") {
		case "login":
			if body["password"] != "pw" {
				w.WriteHeader(401)
				w.Write([]byte(`{"error":"Incorrect password."}`))
				return
			}
			// Secure cookie, like the real server: must still be sent back over http.
			http.SetCookie(w, &http.Cookie{Name: "PHPSESSID", Value: "abc", Secure: true, HttpOnly: true})
			w.Write([]byte(`{"ok":true,"admin_name":"Saugata"}`))
		case "admin_schedule":
			if c, err := r.Cookie("PHPSESSID"); err != nil || c.Value != "abc" {
				w.WriteHeader(401)
				w.Write([]byte(`{"error":"Admin login required."}`))
				return
			}
			w.Write([]byte(`{"days":[]}`))
		case "bad":
			w.WriteHeader(409)
			w.Write([]byte(`{"error":"That date is already on the board."}`))
		case "html":
			w.Write([]byte(`<html>not json</html>`))
		}
	}))
}

func TestLoginPersistsSession(t *testing.T) {
	srv := fakeServer(t)
	defer srv.Close()
	sess := filepath.Join(t.TempDir(), "s.json")

	c, _ := New(srv.URL, sess)
	if _, err := c.Call("admin_schedule", nil, nil); !IsAuth(err) {
		t.Fatalf("want auth error before login, got %v", err)
	}
	if _, err := c.Call("login", map[string]string{"password": "pw"}, nil); err != nil {
		t.Fatal(err)
	}
	// A fresh client must pick the saved session up from disk.
	c2, _ := New(srv.URL, sess)
	if !c2.HasSession() {
		t.Fatal("session not saved")
	}
	if _, err := c2.Call("admin_schedule", nil, nil); err != nil {
		t.Fatalf("after login: %v", err)
	}
	if err := c2.ClearSession(); err != nil {
		t.Fatal(err)
	}
	c3, _ := New(srv.URL, sess)
	if c3.HasSession() {
		t.Fatal("session not cleared")
	}
}

func TestErrors(t *testing.T) {
	srv := fakeServer(t)
	defer srv.Close()
	c, _ := New(srv.URL, "")
	_, err := c.Call("bad", nil, nil)
	var e *Error
	if !errors.As(err, &e) || e.Status != 409 || e.Message != "That date is already on the board." {
		t.Fatalf("got %v", err)
	}
	if _, err := c.Call("html", nil, nil); err == nil {
		t.Fatal("want error for non-JSON")
	}
}
