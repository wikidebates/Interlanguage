# Private local direct-pair transport (draft, #398)

The real source observer and existing single-use HMAC challenge are reused.
The dependent client makes exactly one HTTP POST over a trusted, fixed Unix
socket; the fixed URL does not select a wiki, host or filesystem path from
the wire. Neither client nor source frame adapter launches a process.
Canonical JSON framing, 4096-byte request/response and header bounds, one
200 application/json response with explicit length, no redirects, proxy,
compression, cookies, fallback or retries. Initial laboratory bounds are
100 ms connect and 500 ms total: these are failure limits, not latency
acceptance criteria. Missing support or any refusal returns null.

No source endpoint is installed or registered by this change. A later farm
companion must provision a separate private listener and source PHP-FPM
runtime, with strict fixed route, method, size, concurrency and timeout
limits. The socket directory and socket must be private and non-symlink;
deployment must also verify all parent paths, ownership, runtime identity
and absence of public routes. Do not give the dependent arbitrary FastCGI
parameters, PHP script selection, configuration selection or access to the
source-private register. Never trust a received pair, epoch, key or path.

The source adapter must run under a live bilateral lease, with independent
trusted source configuration. The dependent coordinator must hold both
leases from challenge creation through source observation, local admission
and synchronous output handoff. Never persist a signed response or use it
as a later permission grant. Key files, FPM pool provisioning and drain
must be independently reviewed. A failed observation is not authenticated
absence. No HTML/Reading admission, independent deadline or coverage
authorization is changed.

The isolated smoke suite exercises a real kernel Unix socket and the actual
authentication primitive with its existing SQL/runtime doubles. The child
process used only by the disposable test server is not an implementation
of the production endpoint. Native source/FPM integration, fail-closed
configuration, revocation races and performance benchmarks are separate
gates.
