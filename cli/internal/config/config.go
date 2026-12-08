// Package config stores per-profile settings and the saved login session.
package config

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
)

// DefaultServer is the production carpool install.
const DefaultServer = "https://smartyonline.in/carpool"

// Profile holds the settings for one carpool install (for example prod or a LAN XAMPP).
type Profile struct {
	Server     string `json:"server,omitempty"`
	CronSecret string `json:"cron_secret,omitempty"`
	Model      string `json:"model,omitempty"`
}

// File is the on-disk config file.
type File struct {
	Profiles map[string]Profile `json:"profiles"`
}

// Dir returns the folder that holds config.json and saved sessions.
// Windows: %APPDATA%\carpool. Linux: ~/.config/carpool. macOS: ~/Library/Application Support/carpool.
func Dir() (string, error) {
	if d := os.Getenv("CARPOOL_CONFIG_DIR"); d != "" {
		return d, nil
	}
	base, err := os.UserConfigDir()
	if err != nil {
		return "", err
	}
	return filepath.Join(base, "carpool"), nil
}

func path() (string, error) {
	d, err := Dir()
	if err != nil {
		return "", err
	}
	return filepath.Join(d, "config.json"), nil
}

// Load reads config.json; a missing file is an empty config.
func Load() (*File, error) {
	p, err := path()
	if err != nil {
		return nil, err
	}
	f := &File{Profiles: map[string]Profile{}}
	b, err := os.ReadFile(p)
	if errors.Is(err, os.ErrNotExist) {
		return f, nil
	}
	if err != nil {
		return nil, err
	}
	if err := json.Unmarshal(b, f); err != nil {
		return nil, fmt.Errorf("reading %s: %w", p, err)
	}
	if f.Profiles == nil {
		f.Profiles = map[string]Profile{}
	}
	return f, nil
}

// Save writes config.json with owner-only permissions (it may hold the cron secret).
func (f *File) Save() error {
	p, err := path()
	if err != nil {
		return err
	}
	if err := os.MkdirAll(filepath.Dir(p), 0o700); err != nil {
		return err
	}
	b, err := json.MarshalIndent(f, "", "  ")
	if err != nil {
		return err
	}
	return os.WriteFile(p, b, 0o600)
}

// Resolve returns the effective profile: config file values, overridden by
// environment variables, overridden by explicit flag values (non-empty).
func Resolve(name, flagServer string) (Profile, error) {
	f, err := Load()
	if err != nil {
		return Profile{}, err
	}
	p := f.Profiles[name]
	if v := os.Getenv("CARPOOL_SERVER"); v != "" {
		p.Server = v
	}
	if v := os.Getenv("CARPOOL_CRON_SECRET"); v != "" {
		p.CronSecret = v
	}
	if v := os.Getenv("CARPOOL_MODEL"); v != "" {
		p.Model = v
	}
	if flagServer != "" {
		p.Server = flagServer
	}
	if p.Server == "" {
		p.Server = DefaultServer
	}
	return p, nil
}

// SessionPath is where the login cookies for a profile are kept.
func SessionPath(profile string) (string, error) {
	d, err := Dir()
	if err != nil {
		return "", err
	}
	return filepath.Join(d, "sessions", profile+".json"), nil
}
