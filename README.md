# API Business-Logic & Workflow Analysis Engine (POC)

Detects workflow-bypass, BOLA and BFLA bugs in Laravel REST APIs by combining
deterministic AST parsing, semantic tagging, a Resource State Graph and auditable YAML rules.
Design reference: *Implementation Guide and Viva Reference* (Nov 2026).

```
Laravel app ──► Stage 1  PHP AST (nikic/php-parser) ─► endpoints, guards, checked states, models
                Stage 2  semantic tags (manual / LLM) ─► resource, action, resulting_state, id_param, is_privileged
                Stage 3  Resource State Graph (NetworkX) ─► what each transition is ALLOWED to start from
                Stage 4  rules.yaml (deterministic)      ─► WORKFLOW-01, BOLA-01, BFLA-01 findings
                Stage 5  report (templates → LLM)        ─► explanation + fix
                Stage 7  evaluate vs ground_truth.json   ─► precision / recall
```

Core idea: **expected protection (from meaning) − protection found in code = finding.**
The tagger only describes meaning. It never decides what is vulnerable.

## Setup

```bash
cd parser && composer install && cd ..          # PHP 8.1+
python -m venv .venv                            # Python 3.10+
.venv\Scripts\Activate.ps1                      # Windows   (macOS/Linux: source .venv/bin/activate)
pip install -r requirements.txt
```

## Run

```bash
python run.py corpus/vulnshop      --tags tags/vulnshop_manual_tags.json
python run.py corpus/guide_example --tags tags/guide_example_manual_tags.json --out out/guide_example
python run.py corpus/laravel_patterns --tags tags/laravel_patterns_manual_tags.json --out out/laravel_patterns

# Stage 1 only, on any Laravel app (no tags needed) - shows how much of the app the parser can read
python run.py ../benchmarks/vapi/vapi --parse-only --schema ../benchmarks/vapi/database/vapi.sql --out out/vapi
dot -Tpng out/rsg.dot -o out/rsg.png            # optional, needs Graphviz
```

Outputs in `out/`: `endpoints.json`, `models.json`, `tags.json`, `lifecycles.json`,
`findings.json`, `report.md`, `rsg.dot`, `eval.json`.

## Test apps

| App | Endpoints | Style | Scored bugs |
|---|---|---|---|
| `corpus/vulnshop` | 15 | `$id` + `findOrFail` | 6 (+1 PRECOND labelled, not scored yet) |
| `corpus/guide_example` | 5 | route model binding (`Order $order`) | 5 (Guide section 10.4) |
| `corpus/laravel_patterns` | 8 | `apiResource`, controller groups, `'Controller@method'`, invokable, closure, FormRequest | 3 |

`--strict` makes `run.py` exit with an error on any false positive or miss. GitHub Actions
(`.github/workflows/ci.yml`) runs all three apps this way on every push and pull request.

Each app folder holds `routes/api.php`, `app/Http/Controllers/`, `database/migrations/` and `ground_truth.json`.

## Layout

| Path | What |
|---|---|
| `parser/extract.php` | Stage 1: all common route styles, route model binding, FormRequests, custom middleware (`Kernel.php`), guards + checked state values, models from classes, migrations and SQL files |
| `engine/stage1_parse.py` | Runs the PHP extractor, summarises guards |
| `engine/stage2_tag.py` | `EndpointTag` (tag format v2) + manual tagger + LLM tagger (provider not connected yet) |
| `engine/stage3_graph.py` | Resource State Graph, lifecycle summary, DOT export |
| `rules/rules.yaml` + `engine/stage4_rules.py` | Rule engine |
| `engine/stage5_report.py` | Markdown report (templates; LLM later) |
| `engine/evaluate.py` | TP/FP/FN, precision, recall, F1 for in-scope bug types |
| `docs/changes/` | What changed in each step and why |

## Documentation

| Document | What it shows |
|---|---|
| [Project status](docs/status/README.md) | Status map of every stage and track, updated on every branch |
| [Architecture](docs/design/architecture.md) | Pipeline, what each stage reads and writes, where the LLM/model is allowed |
| [Database design (ERD)](docs/design/erd.md) | Stage 6 tables and relationships |
| [Scan sequence](docs/design/sequence-scan.md) | Order of calls during a scan (CLI today, web upload later) |
| [Use cases](docs/design/use-cases.md) | Actors and what they do with the system |
| [Data formats](docs/design/data-formats.md) | Every JSON file the engine writes, with real examples |
| [Changelog](CHANGELOG.md) | Short history of changes |
| [Change notes](docs/changes/) | Detailed explanation of each step |

## Honest status

Both 100% scores use **hand-written tags** on apps **we wrote ourselves**, so they only show
that parsing, graph and rules work together. The real results will come from the LLM / specialised
tagger and from apps the rules were not written against.
