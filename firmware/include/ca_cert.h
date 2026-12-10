#pragma once

// PEM of the root CA that signed the backend's TLS certificate.
//
// - Let's Encrypt: paste "ISRG Root X1" (https://letsencrypt.org/certificates/).
// - Private CA: paste the CA certificate (recommended: then no public CA can
//   impersonate the backend).
//
// While this is empty the agent refuses https:// connections (fails closed).
static const char RG_ROOT_CA_PEM[] = R"PEM(
)PEM";
