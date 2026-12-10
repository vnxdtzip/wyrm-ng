# Wyrm-ng proxy edge (Go). Static binary on a minimal runtime.
FROM golang:1.26-alpine AS build
WORKDIR /src

# Cache modules first.
COPY go.mod go.sum ./
RUN go mod download

COPY . .
# CGO off: modernc.org/sqlite is pure Go and pgx needs no C, so the binary is
# fully static and runs on scratch/alpine without libc surprises.
RUN CGO_ENABLED=0 go build -trimpath -ldflags="-s -w" -o /out/gateway ./cmd/gateway

FROM alpine:3.20
RUN apk add --no-cache ca-certificates && adduser -D -u 10001 gateway
USER gateway
COPY --from=build /out/gateway /usr/local/bin/gateway

# 7443 tunnel (agents), 8080 HTTP/CONNECT proxy, 1080 SOCKS5.
EXPOSE 7443 8080 1080
ENTRYPOINT ["/usr/local/bin/gateway"]
