FROM golang:1.25 AS build

WORKDIR /src
COPY go.mod go.sum ./
RUN go mod download
COPY *.go ./
RUN CGO_ENABLED=0 go build -trimpath -o /mailguard .

FROM scratch

COPY --from=build /mailguard /mailguard
COPY mailguard.yaml /etc/mailguard.yaml
USER 65534:65534
ENTRYPOINT ["/mailguard"]
