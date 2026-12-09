package kit_test

import (
	"context"
	"errors"
	"os"
	"path/filepath"
	"testing"

	"github.com/Probesys/agentj/milter/milter-kit-go/kit"
)

func TestPublicConfigurationAndCancellation(t *testing.T) {
	path := filepath.Join(t.TempDir(), "milter.sock")
	settings := kit.Config{Listen: "unix:" + path, Pipeline: []string{"passthrough"}}
	if err := kit.Check(settings); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(path); !os.IsNotExist(err) {
		t.Fatal("Check opened listener", err)
	}
	ctx, cancel := context.WithCancel(context.Background())
	cancel()
	if err := kit.Serve(ctx, settings, nil); !errors.Is(err, context.Canceled) {
		t.Fatal(err)
	}
	if _, err := os.Stat(path); !os.IsNotExist(err) {
		t.Fatal("canceled Serve opened listener", err)
	}
}
