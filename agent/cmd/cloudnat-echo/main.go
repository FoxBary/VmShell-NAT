package main

import (
	"cloudnat.local/agent/internal/echo"
	"crypto/tls"
	"flag"
	"log"
	"net/http"
	"time"
)

func main() {
	listen := flag.String("listen", ":443", "dedicated TLS listener")
	cert := flag.String("cert", "", "certificate chain with IP SAN")
	key := flag.String("key", "", "private key path")
	allow := flag.String("allow", "", "comma separated source IPv4s")
	flag.Parse()
	handler, err := echo.Handler(*allow)
	if err != nil {
		log.Fatal(err)
	}
	srv := &http.Server{Addr: *listen, Handler: handler, ReadHeaderTimeout: 3 * time.Second, ReadTimeout: 4 * time.Second, WriteTimeout: 4 * time.Second, IdleTimeout: 5 * time.Second, MaxHeaderBytes: 8192, TLSConfig: &tls.Config{MinVersion: tls.VersionTLS12}}
	log.Fatal(srv.ListenAndServeTLS(*cert, *key))
}
