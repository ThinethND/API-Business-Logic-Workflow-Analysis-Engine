# Changelog

All notable changes, newest first. Each entry links to its detailed explanation in `docs/changes/`.

## 2026-12-28 — `docs/design-architecture-erd`
### Added
- Design documents in `docs/design/`: architecture, ERD (Stage 6 database), scan sequence, use cases, data formats.
- Project status map in `docs/status/` (source `.dot` + picture), updated on every branch.
- This changelog.
### Changed
- README: new "Documentation" section linking to the design docs and status map.

Details: [docs/changes/2026-12-28-docs-design-architecture-erd.md](docs/changes/2026-12-28-docs-design-architecture-erd.md)

## 2026-12-23 — Step 1
### Changed
- Tag format v2 (Implementation Guide 8.6): `resource`, `action`, `resulting_state`, `id_param`, `is_privileged`.
- Stage 3 infers where each transition can start from the code and migrations.
- Rules renamed to the guide's three checks: WORKFLOW-01, BOLA-01, BFLA-01.
### Added
- Parser: route model binding, checked state values, migrations.
- Test app `corpus/guide_example` (the guide's running example).

Details: [docs/changes/2026-12-23-step1-tag-format-v2-and-parser.md](docs/changes/2026-12-23-step1-tag-format-v2-and-parser.md)

## 2026-12-15 — Initial commit
### Added
- Walking skeleton: Stages 1–5 and 7, test app `corpus/vulnshop`.
