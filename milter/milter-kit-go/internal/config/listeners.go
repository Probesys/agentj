package config

import (
	"errors"
	"fmt"
	"io"
	"maps"
	"os"
	"path/filepath"
	"slices"
	"strings"

	"go.yaml.in/yaml/v3"
)

// Listener is a named endpoint with its own pipeline and resource limits.
type Listener struct {
	Name   string
	Config Config
}

// Load reads and validates a YAML document containing named listeners.
func Load(path string) ([]Listener, error) {
	file, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer file.Close()

	var document struct {
		Listeners map[string]Config `yaml:"listeners"`
	}
	decoder := yaml.NewDecoder(file)
	decoder.KnownFields(true)
	if err := decoder.Decode(&document); err != nil {
		return nil, err
	}
	var extra any
	if err := decoder.Decode(&extra); !errors.Is(err, io.EOF) {
		if err != nil {
			return nil, err
		}
		return nil, errors.New("configuration must contain exactly one YAML document")
	}

	listeners := make([]Listener, 0, len(document.Listeners))
	for _, name := range slices.Sorted(maps.Keys(document.Listeners)) {
		listeners = append(listeners, Listener{Name: name, Config: document.Listeners[name]})
	}
	return ValidateListeners(listeners)
}

// ValidateListeners returns a validated copy with defaults for each listener.
func ValidateListeners(listeners []Listener) ([]Listener, error) {
	if len(listeners) == 0 {
		return nil, errors.New("configure at least one listener")
	}
	validated := slices.Clone(listeners)
	names := make(map[string]bool, len(listeners))
	addresses := make(map[string]string, len(listeners))
	spools := make(map[string]string, len(listeners))
	for i := range validated {
		listener := &validated[i]
		name := listener.Name
		if strings.TrimSpace(name) == "" {
			return nil, errors.New("listener name must not be empty")
		}
		if names[name] {
			return nil, fmt.Errorf("duplicate listener name %q", name)
		}
		names[name] = true
		if err := listener.Config.Validate(); err != nil {
			return nil, fmt.Errorf("listener %q: %w", name, err)
		}
		address := listener.Config.Listen
		if path, unix := strings.CutPrefix(address, "unix:"); unix {
			address = "unix:" + filepath.Clean(path)
		}
		if owner, exists := addresses[address]; exists {
			return nil, fmt.Errorf("listeners %q and %q share listen address %s", owner, name, address)
		}
		addresses[address] = name
		if dir := listener.Config.Spool.Directory; dir != "" {
			dir = filepath.Clean(dir)
			if owner, exists := spools[dir]; exists {
				return nil, fmt.Errorf("listeners %q and %q share spool directory %s", owner, name, dir)
			}
			spools[dir] = name
		}
	}
	return validated, nil
}
