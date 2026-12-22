package main

import (
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"strings"

	"go.yaml.in/yaml/v3"
)

func loadConfig(path string) (map[string]string, error) {
	file, err := os.Open(path)
	if err != nil {
		return nil, err
	}
	defer file.Close()

	type listenerConfig struct {
		Listen string `yaml:"listen"`
	}
	var settings struct {
		Listeners map[string]listenerConfig `yaml:"listeners"`
	}
	decoder := yaml.NewDecoder(file)
	decoder.KnownFields(true)
	if err := decoder.Decode(&settings); err != nil {
		return nil, err
	}
	if err := decoder.Decode(new(any)); err != io.EOF {
		return nil, errors.New("expected a single YAML document")
	}
	if len(settings.Listeners) == 0 {
		return nil, errors.New("configure at least one listener")
	}

	addresses := make(map[string]string, len(settings.Listeners))
	for name, listener := range settings.Listeners {
		if strings.TrimSpace(name) == "" {
			return nil, errors.New("listener name must not be empty")
		}
		address, tcp := strings.CutPrefix(listener.Listen, "tcp:")
		if _, port, err := net.SplitHostPort(address); !tcp || err != nil || port == "" {
			return nil, fmt.Errorf(`listener %q: listen must be a TCP address with a port, for example "tcp::8892"`, name)
		}
		addresses[name] = address
	}
	return addresses, nil
}
