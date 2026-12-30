package main

import (
	"maps"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestLoadConfig(t *testing.T) {
	path := writeTestConfig(t, `
listeners:
  before_amavis:
    listen: "tcp::8892"
  after_amavis:
    listen: "tcp:127.0.0.1:8893"
`)
	addresses, err := loadConfig(path)
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]string{
		"before_amavis": ":8892",
		"after_amavis":  "127.0.0.1:8893",
	}
	if !maps.Equal(addresses, want) {
		t.Fatalf("listeners = %v, want %v", addresses, want)
	}
}

func TestLoadConfigSingleListener(t *testing.T) {
	path := writeTestConfig(t, `listeners: {before_amavis: {listen: "tcp::8892"}}`)
	addresses, err := loadConfig(path)
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]string{"before_amavis": ":8892"}
	if !maps.Equal(addresses, want) {
		t.Fatalf("listeners = %v, want %v", addresses, want)
	}
}

func TestLoadConfigRejectsInvalidConfiguration(t *testing.T) {
	const listener = `listeners: {inbound: {listen: "tcp::8892"}}`

	for _, tt := range []struct {
		name   string
		source string
		want   string
	}{
		{"no listeners", `listeners: {}`, "configure at least one listener"},
		{"missing port", `listeners: {inbound: {listen: "tcp::"}}`, `listener "inbound": listen must be a TCP address`},
		{"unknown field", `listeners: {inbound: {listen: "tcp::8892", pipeline: []}}`, "field pipeline not found"},
		{"multiple documents", listener + "\n---\n" + listener, "expected a single YAML document"},
	} {
		t.Run(tt.name, func(t *testing.T) {
			_, err := loadConfig(writeTestConfig(t, tt.source))
			if err == nil || !strings.Contains(err.Error(), tt.want) {
				t.Fatalf("expected error containing %q, got %v", tt.want, err)
			}
		})
	}
}

func writeTestConfig(t *testing.T, source string) string {
	t.Helper()
	path := filepath.Join(t.TempDir(), "mailguard.yaml")
	if err := os.WriteFile(path, []byte(source), 0600); err != nil {
		t.Fatal(err)
	}
	return path
}
