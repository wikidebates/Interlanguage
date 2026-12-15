# Private direct-pair observation authentication (draft, #398)

This increment is deliberately not a network endpoint, a transport, a cache
format or an admission policy. It is an authentication envelope for the exact
single-native-link source observation already tested in the disposable farm.
No first-render hook uses it.

A future reviewed local/private coordinator must independently configure the
same source/dependent wiki IDs, language codes and distinct current security
epochs on both runtimes, and a dedicated, high-entropy 32-byte key. Never
derive the key from a public epoch or reuse a payload seal key. These inputs
are trusted local configuration, not received request data. The primitive
does not provision or persist secrets. A shared key establishes integrity
between mutually trusted runtimes, not protection from a compromised runtime.

The dependent creates one fresh, random, single-use challenge, bound to the
exact pair, source page ID and peer title. The source validates the request
HMAC and its five-second freshness window before running the native source
observer, then signs only the observed minimal identity. It rechecks expiry
after observation. Request and response HMAC domains are distinct. The
dependent consumes its private pending challenge on either success or
failure; the response is bound to the exact original challenge. Never persist
or log the key, request, response or pending challenge. Refuse missing,
malformed, stale, unauthenticated or mismatched data; do not retry an old
challenge. A null result is only failure, never authenticated absence.

The next increment must provide a private, bounded transport using strict
framing (including rejection of duplicate keys), deadline and size controls,
independent trusted provisioning and no public endpoint or arbitrary wiki
selection. Repeated signed requests within the short window can still cause
work at the source: the transport must bound that work. Source authentication
does not replace the live paired fence, native dependent observation, source
freshness or final V3 checks. The same bilateral lease must cover both
observations and synchronous output handoff. Do not serve from a saved
response, skip the local permissions, or infer current permission from a
previous signature. No source-private manifest or register generation is
transferred.

The isolated test uses existing source/target doubles. Actual transport,
security configuration, integrated native recipe, performance and review
remain required before any consumer or production activation.
