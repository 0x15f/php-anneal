# Security and private artifacts

Anneal runs trusted PHP from the project configuration, Composer autoload and optional application bootstrap. Only compile applications you trust. It is not an execution sandbox.

Builds contain rewritten application source and class/registration metadata. Keep them outside the web document root, use filesystem access controls, and never publish them as package fixtures or public build logs. Directories/files created by Anneal use restrictive permissions. Staging and final build directories also ignore all their contents through a local `.gitignore`; this does not override already-tracked files or an explicit force-add. The CLI has no telemetry or remote upload feature.

Hash verification detects changed inputs and artifacts; it is not a signature against an attacker who can rewrite the manifest. An immutable deployment and trusted artifact provenance remain necessary.

Raw SQL intrinsics do not sanitize input. Keep values in parameter bindings and validate dynamic identifiers separately.

For a vulnerability report, provide a minimal synthetic reproduction and affected versions. Do not include secrets or proprietary application material in a public issue.
