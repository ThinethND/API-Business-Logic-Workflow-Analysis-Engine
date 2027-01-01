# Project status

![Project status](project-status.png)

This picture is updated on every branch. The source is [`project-status.dot`](project-status.dot):
change a box's text or `fillcolor`, then regenerate the picture with

```powershell
dot -Tpng -Gdpi=110 docs/status/project-status.dot -o docs/status/project-status.png
```

| Colour | Meaning |
|---|---|
| Green `#C8E6C9` | Done for the POC |
| Amber `#FFE0B2` | Works, but only partly |
| Grey `#E0E0E0` | Not started |

## History

| Date | Branch | What moved |
|---|---|---|
| 15 Dec 2026 | `main` (initial commit) | Walking skeleton: all stages exist, own test app only |
| 23 Dec 2026 | `main` (Step 1) | Guide tag format, Stage 3 v1, migrations, route model binding, `guide_example` |
| 28 Dec 2026 | `docs/design-architecture-erd` | Design docs (architecture, ERD, sequence, use cases, data formats); status map added |
| 31 Dec 2026 – 1 Jan 2027 | `feature/step2-real-laravel-parser` | Parser reads 5 real apps (841 endpoints, 100% of handlers), CI added, third dev app |
