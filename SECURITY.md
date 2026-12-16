# Security

[Report a vulnerability privately on GitHub](https://github.com/dayemsiddiqui/spinto-php/security/advisories/new). Use this channel for authorization bypasses, namespace leaks, unredacted secrets, or other security concerns.

Please include the Spinto PHP, Laravel, Durable Workflow, and PHP versions, the selected storage reader, the affected screen or endpoint, and the smallest reproduction you can make with synthetic data. Explain what the viewer could access and what you expected the application to allow.

Leave out real workflow payloads, credentials, session cookies, and customer information. Avoid posting sensitive examples in public issues, pull requests, or screenshots.

## Before deployment

- Check the dashboard, reports, and JSON endpoints as a guest, a regular user, and an authorized operator.
- Review [data visibility](docs/configuration.md#data-visibility) before enabling previews or application-wide queue monitoring.
- Keep the local demo off public networks. It intentionally allows guest access.
