# Branch `docs/design-architecture-erd` (28 Dec 2026)

## Summary

Documentation only: **no engine code changed**, so both test apps give the same results as before
(`vulnshop` TP=6 FP=0 FN=0, `guide_example` TP=5 FP=0 FN=0).

The diagrams are written as **Mermaid** text inside Markdown. GitHub draws them automatically
when you open the file, and they are versioned like code, so they change in the same commits as
the code they describe.

## New files

| File | What it contains | Why |
|---|---|---|
| `docs/design/architecture.md` | Pipeline diagram (Stages 0–7); table of what each stage reads and writes; PHP/Python boundary diagram; where an LLM or model is allowed | The one-page overview for the thesis and the viva |
| `docs/design/erd.md` | ER diagram for the Stage 6 database: `projects`, `scans`, `uploaded_files`, `endpoints`, `findings`, `reports`; table descriptions; design decisions | Stage 6 is designed now so it fits the existing JSON outputs; built later |
| `docs/design/sequence-scan.md` | Two sequence diagrams: today's command-line scan, and the planned web-upload scan | Shows the order of calls between components |
| `docs/design/use-cases.md` | Actors (developer, security reviewer, researcher), use-case diagram, use-case table with status | Requirements view of the system |
| `docs/design/data-formats.md` | Every JSON file the engine writes, with real example values from `guide_example` | The contract between stages; also the format the dataset and model must follow |
| `docs/status/project-status.dot` | Status map source (Graphviz) | Editable text, so status changes show up in Git history |
| `docs/status/project-status.png` | The rendered status map | The picture to show the supervisor |
| `docs/status/README.md` | Shows the picture, explains the colours and how to regenerate it, plus a history table | GitHub displays this automatically when you open `docs/status/` |
| `CHANGELOG.md` | Short history of every change, newest first | Standard file in professional repos |
| `docs/changes/2026-12-28-docs-design-architecture-erd.md` | This file | |

## Changed files

| File | Change |
|---|---|
| `README.md` | New **Documentation** section with links to the design docs, status map, changelog and change notes |

## ERD design decisions (short)

- **6 tables**: the guide's 5 (`projects, scans, endpoints, findings, reports`) plus `uploaded_files`,
  because the supervisor asked for direct file upload in Stage 0.
- **JSON columns** for lists that are only displayed (middleware, guards, tags, evidence).
- Each table is filled from a file the engine already writes, so the analysis code does not
  change when the database is added.

## Notes on the data-format examples

All example values in `data-formats.md` were copied from a real run of
`python run.py corpus/guide_example --tags tags/guide_example_manual_tags.json`
on the code currently on `main`, so they match what the engine really outputs.

## How to check

1. Push the branch and open any file in `docs/design/` on GitHub: the diagrams should be drawn.
2. Open `docs/status/` on GitHub: the status picture should be shown.
3. Run both test apps; the results must be unchanged:
   ```powershell
   python run.py corpus/vulnshop --tags tags/vulnshop_manual_tags.json
   python run.py corpus/guide_example --tags tags/guide_example_manual_tags.json --out out/guide_example
   ```
