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

	authservDomain := os.Getenv("AUTHSERV_DOMAIN")
	if authservDomain == "" {
		authservDomain = os.Getenv("DOMAIN")
	}
	listeners, err := loadConfig(*configPath, authservDomain)
	if err != nil {
		log.Fatalf("read config %s: %v", *configPath, err)
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	if err := serve(ctx, listeners); err != nil {
		log.Fatal(err)
	}
}
