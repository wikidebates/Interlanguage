# Native witness producer, central runtime only (#398)

The optional producer is wired to the native 1.43 RevisionDataUpdates,
LinksUpdate and LinksUpdateComplete callbacks. It binds the actual already
materialized ParserOutput to the matching update object, rechecks the
original witness before native writes and again at native completion, and
consumes each candidate and
completion token once. An unwitnessed or deletion update advances the
pending generation as well. A failed begin is not swallowed. A failed
completion leaves the row unreadable. No rendering, registration write or
fallback is added to anonymous cache HIT.

The new configuration InterlanguageNativeWitnessWriterWiki defaults to
false. Only the exact central wiki identity in the modern central extension
can opt in. Never set it on the dependent runtime. Activation requires the
reviewed schema and grants first, and verified callback coverage for all
native link writers. This writer currently supersedes the register for every
native link update, including non-main updates; measure its cost before any
bulk refresh. No backfill or new parser is introduced here.

**Not an activation procedure.** Before enabling the private source pool,
enforce the writer setting in that pool's entrypoint and independently
review matching source/dependent security epochs and configuration writers.
Start with a newly provisioned empty register. Withdraw pair approvals,
drain all affected workers, and invalidate stale register evidence before
changing or disabling writer policy or restoring a backup; a previous
committed register row is not a proof of uninterrupted writer coverage.
Do not start a new source epoch using rows generated during an unreviewed
interval. Do not copy the disposable laboratory hooks into production.

The existing isolated regression suite exercises the hook class with native
contract doubles. Real MariaDB/MediaWiki tests of ordinary web and CLI
edits, refreshLinks, deletion/restore, moves, merge, visibility, rollback,
concurrent completion and independent grants are still required. Test
without the laboratory writer so two writers cannot coexist. The normal
Farm updater rejects the separately introduced SQL definition; provision
and verify the private central schema through an independently reviewed
migration, not a global schema bypass.
