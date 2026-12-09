FROM golang:1.25 AS build
WORKDIR /src
COPY milter/milter-kit-go/go.mod milter/milter-kit-go/go.sum ./
RUN go mod download
COPY milter/milter-kit-go/cmd/ ./cmd/
COPY milter/milter-kit-go/internal/ ./internal/
COPY milter/milter-kit-go/kit/ ./kit/
RUN CGO_ENABLED=0 go build -trimpath -o /milter-kit-go ./cmd/milter-kit-go

FROM debian:trixie-slim
LABEL org.opencontainers.image.licenses="AGPL-3.0-only"
COPY --from=build /milter-kit-go /usr/local/bin/milter-kit-go
COPY LICENSE /usr/share/licenses/milter-kit-go/LICENSE
ENTRYPOINT ["/usr/local/bin/milter-kit-go"]
