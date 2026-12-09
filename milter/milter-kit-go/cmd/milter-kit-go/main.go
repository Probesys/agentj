package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"os"
	"os/signal"
	"syscall"

	"github.com/Probesys/agentj/milter/milter-kit-go/kit"
)

func main() {
	if err := run(os.Args[1:]); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}

func run(args []string) error {
	if len(args) == 0 || (args[0] != "check" && args[0] != "serve") {
		return errors.New("usage: milter-kit-go (check|serve) -config path.yaml")
	}
	flags := flag.NewFlagSet(args[0], flag.ContinueOnError)
	path := flags.String("config", "", "YAML configuration path")
	if err := flags.Parse(args[1:]); err != nil {
		return err
	}
	if *path == "" || flags.NArg() != 0 {
		return errors.New("-config is required and positional arguments are not supported")
	}
	listeners, err := kit.Load(*path)
	if err != nil {
		return fmt.Errorf("configuration: %w", err)
	}
	if args[0] == "check" {
		if err := kit.CheckListeners(listeners); err != nil {
			return err
		}
		fmt.Println("configuration valid")
		return nil
	}
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	return kit.ServeListeners(ctx, listeners, slog.New(slog.NewTextHandler(os.Stderr, nil)))
}
