package main

import (
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"testing"
)

func TestLoadConfig(t *testing.T) {
	path := writeTestConfig(t, `
listeners:
  before_amavis:
    listen: "tcp::8892"
    pipeline: [authentication]
  after_amavis:
    listen: "tcp:127.0.0.1:8893"
`)
	addresses, err := loadConfig(path, "mx.installation.example")
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]listenerConfig{
		"before_amavis": {Listen: "tcp::8892", Pipeline: []milterStage{stageAuthentication}, authservDomain: "mx.installation.example"},
		"after_amavis":  {Listen: "tcp:127.0.0.1:8893", authservDomain: "mx.installation.example"},
	}
	if !reflect.DeepEqual(addresses, want) {
		t.Fatalf("listeners = %v, want %v", addresses, want)
	}
}

func TestLoadConfigSingleListener(t *testing.T) {
	path := writeTestConfig(t, `listeners: {before_amavis: {listen: "tcp::8892"}}`)
	listeners, err := loadConfig(path, "mx.installation.example")
	if err != nil {
		t.Fatal(err)
	}
	want := map[string]listenerConfig{
		"before_amavis": {Listen: "tcp::8892", authservDomain: "mx.installation.example"},
	}
	if !reflect.DeepEqual(listeners, want) {
		t.Fatalf("listeners = %v, want %v", listeners, want)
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
		{"unknown field", `listeners: {inbound: {listen: "tcp::8892", unknown: []}}`, "field unknown not found"},
		{"multiple documents", listener + "\n---\n" + listener, "expected a single YAML document"},
	} {
		t.Run(tt.name, func(t *testing.T) {
			_, err := loadConfig(writeTestConfig(t, tt.source), "mx.installation.example")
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
