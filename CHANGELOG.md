# Changelog

All notable changes, newest first. Each entry links to its detailed explanation in `docs/changes/`.

## 2026-12-31 — `feature/step2-real-laravel-parser`
### Added
- Parser reads all common Laravel route styles: `'Controller@method'` strings, invokable controllers,
  `Route::controller()` groups, `Route::apiResource` / `Route::resource` (with `only` / `except`), closure routes.
- FormRequest `authorize()` checks count as guards.
- Custom middleware: aliases from `app/Http/Kernel.php` are analysed, including checks that depend on a
  route parameter (e.g. `lab.basic:...,owned`).
- Models from model classes (`$table`) and from SQL schema files (`CREATE TABLE`), not only migrations.
  User tables are owned by the user they describe.
- `run.py --parse-only`, `--schema`, `--strict`.
- Development app `corpus/laravel_patterns` (8 endpoints, 3 bugs) and its tags.
- GitHub Actions CI running all three development apps with `--strict`.
- Full class names (namespace + `use` lines) so same-name controllers are told apart; controllers found
  anywhere under `app/`; `Route::group([...])` array syntax and `Route::namespace()`; `routes/api*.php` files.
- Unused `Route::resource` actions (method not defined in the controller) are skipped.
### Result
- Real projects: vAPI 33/33, BookStack 85/85, Snipe-IT 289/289, Monica 257/257, Koel 177/177
  handlers read (841 endpoints). Before: vAPI 0/33.
- Development apps unchanged or passing: vulnshop 6/6, guide_example 5/5, laravel_patterns 3/3.

Details: [docs/changes/2026-12-31-step2-real-laravel-parser.md](docs/changes/2026-12-31-step2-real-laravel-parser.md)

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
