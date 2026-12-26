# Grafana Alloy for OPNsense

## Task interface

Use the root justfile for project tasks. Run `just check` before submitting changes. Qualify packages in a disposable OPNsense guest matching the supported release.

## Code review rules

- Update the design status and affected user documentation in the same PR as behaviour changes.
- Keep credentials, configuration dumps and private infrastructure details out of examples, CI and test evidence. Use synthetic fixtures.
- Fleet owns all pipelines in Fleet mode. Test both modes through the same settings and rendering path.
- Keep the runtime and OPNsense service in separate packages. Verify both package ownership and recovery on upgrade.
- Keep public PR jobs on GitHub-hosted workers. Never supply lab secrets to those jobs.
