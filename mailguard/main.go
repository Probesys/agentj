package main

import (
	"context"
	"flag"
	"log"
	"os"
	"os/signal"
	"syscall"
)

func main() {
	configPath := flag.String("config", "/etc/mailguard.yaml", "path to the YAML configuration file")
	flag.Parse()

	addresses, err := loadConfig(*configPath)
	if err != nil {
		log.Fatalf("read config %s: %v", *configPath, err)
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	if err := serve(ctx, addresses); err != nil {
		log.Fatal(err)
	}
}
