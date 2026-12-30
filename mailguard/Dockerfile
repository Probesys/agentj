FROM golang:1.27 AS build

ENV CGO_ENABLED=0
WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY *.go ./
RUN go build -trimpath -o /mailguard .

# Include notices for the Go runtime and the modules linked into Mailguard.
RUN set -eu; \
    goroot="$(go env GOROOT)"; \
    mkdir -p /licenses/go; \
    cp "$goroot/LICENSE" "$goroot/PATENTS" /licenses/go/; \
    modules="$(go list -deps -f '{{with .Module}}{{if not .Main}}{{.Path}} {{.Dir}}{{end}}{{end}}' .)"; \
    printf '%s\n' "$modules" | sort -u | while read -r module directory; do \
        [ -n "$module" ] || continue; \
        destination="/licenses/$module"; \
        mkdir -p "$destination"; \
        cp "$directory/LICENSE" "$destination/"; \
        for notice in NOTICE PATENTS; do \
            if [ -f "$directory/$notice" ]; then \
                cp "$directory/$notice" "$destination/"; \
            fi; \
        done; \
    done

FROM scratch

COPY --from=build /mailguard /mailguard
COPY --from=build /licenses /licenses
COPY mailguard.yaml /etc/mailguard.yaml
USER 65534:65534
ENTRYPOINT ["/mailguard"]
