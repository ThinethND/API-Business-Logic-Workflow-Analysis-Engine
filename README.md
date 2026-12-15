# API Business-Logic & Workflow Analysis Engine (POC)

Detects BOLA, BFLA and workflow state-bypass bugs in Laravel REST APIs by combining
deterministic AST parsing, LLM semantic tagging, a Resource State Graph and auditable YAML rules.

```
Laravel app ──► Stage 1  PHP AST (nikic/php-parser) ─► endpoints + guards found in code
                Stage 2  semantic tags (LLM / manual) ─► what each endpoint is MEANT to do
                Stage 3  Resource State Graph (NetworkX) ─► states + transitions + guards
                Stage 4  rules.yaml (deterministic)     ─► findings with evidence
                Stage 5  report (template → LLM)        ─► explanation + fix
                Stage 7  evaluate vs ground_truth.json  ─► precision / recall
```

Core idea: **expected protection (from intent) − protection found in code = finding.**
The LLM only describes intent. It never decides what is vulnerable.

## Setup

```bash
# PHP side (PHP 8.1+)
cd parser && composer install && cd ..

# Python side (3.10+)
python -m venv .venv && source .venv/bin/activate      # Windows: .venv\Scripts\activate
pip install -r requirements.txt
```

## Run

```bash
python run.py corpus/vulnshop --tags tags/vulnshop_manual_tags.json
dot -Tpng out/rsg.dot -o out/rsg.png    # optional, needs Graphviz
```

Outputs in `out/`: `endpoints.json`, `tags.json`, `findings.json`, `report.md`, `rsg.dot`, `eval.json`.

## Layout

| Path | What |
|---|---|
| `corpus/vulnshop/` | Test Laravel app: 15 endpoints, 7 planted bugs |
| `corpus/vulnshop/ground_truth.json` | Hand labels, written before detection |
| `parser/extract.php` | Stage 1: routes, middleware, model loads, state writes, guards |
| `tags/` | Manual Stage 2 tags (stand-in now; reference for scoring the LLM later) |
| `engine/stage2_tag.py` | Tag schema + LLM tagger (`--llm`) |
| `engine/stage3_graph.py` | Resource State Graph + DOT export |
| `rules/rules.yaml` + `engine/stage4_rules.py` | Rule engine |
| `engine/stage5_report.py` | Markdown report (template now, LLM later) |
| `engine/evaluate.py` | TP/FP/FN, precision, recall, F1 |

## Honest status

The 100% score on `vulnshop` uses **hand-written tags** on an app **I built myself**, so it only shows
that the parser, graph and rules work together. The real result for the POC is the run with `--llm` tags,
plus a second app that the rules were not written against.
