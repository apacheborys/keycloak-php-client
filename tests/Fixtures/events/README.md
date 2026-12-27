# Shared event vectors

Copies of the vectors in [keycloak-event-delivery/docs](https://github.com/apacheborys/keycloak-event-delivery/tree/main/docs),
which the Java extension's tests read too:

- `signature-vectors.json`: `X-Keycloak-Signature` headers for given secrets, timestamps and bodies;
- `mapping-vectors.json`: Keycloak's stored events, as its Admin API returns them, and the envelope each must give.

Do not edit them here. When the extension's copies change, copy them again; keycloak-cluster's
`make events-vectors-check` compares the two.
