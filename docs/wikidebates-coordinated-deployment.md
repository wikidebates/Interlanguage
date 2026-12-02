# Coordinated deployment

This component uses the central [Wikidebates Farm deployment coordinator](https://github.com/wikidebates/wikidebates-mediawiki-farm/blob/main/docs/coordinated-deployment.md).

An up-to-date pull request runs the source checks while Farm tests the exact candidate gitlink. In pilot mode, use the `deployment-pilot` label and wait for `farm-preflight` before merging with a regular merge commit. The Farm draft stays unmerged until the pilot is explicitly activated. No production code is changed by this documentation.
