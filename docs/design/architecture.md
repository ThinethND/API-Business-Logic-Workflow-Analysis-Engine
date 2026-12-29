# Architecture

The engine is a pipeline of stages. Each stage reads the previous stage's output and writes its
own output file to `out/`, so every intermediate result can be inspected.

Design rule: **deterministic code decides what is vulnerable** (Stages 1, 3, 4).
A semantic tagger (Stage 2) only describes what an endpoint is *meant* to do,
and Stage 5 only explains findings that Stage 4 already proved.

## Pipeline

```mermaid
flowchart LR
    IN["Stage 0<br/>Input<br/>Laravel code files"]
    S1["Stage 1<br/>Structural parsing<br/>PHP AST"]
    S2["Stage 2<br/>Semantic tagging<br/>manual / LLM / own model"]
    S3["Stage 3<br/>Resource State Graph<br/>NetworkX"]
    S4["Stage 4<br/>Rule engine<br/>rules.yaml"]
    S5["Stage 5<br/>Report<br/>templates / LLM"]
    S6["Stage 6<br/>Storage + UI<br/>MySQL + Vue"]
    S7["Stage 7<br/>Evaluation<br/>vs ground truth"]

    IN --> S1 --> S2 --> S3 --> S4 --> S5 --> S6
    S4 --> S7
```

## What each stage reads and writes

| Stage | Code | Reads | Writes (in `out/`) |
|---|---|---|---|
| 0 Input | `run.py` (CLI for now) | A folder with `routes/api.php`, `app/Http/Controllers/`, `database/migrations/` | — |
| 1 Parsing | `parser/extract.php`, `engine/stage1_parse.py` | PHP source files | `endpoints.json`, `models.json` |
| 2 Tagging | `engine/stage2_tag.py` | endpoints | `tags.json` |
| 3 State graph | `engine/stage3_graph.py` | endpoints, tags, models | `lifecycles.json`, `rsg.dot` |
| 4 Rules | `engine/stage4_rules.py`, `rules/rules.yaml` | endpoints, tags, models, graph | `findings.json` |
| 5 Report | `engine/stage5_report.py` | findings | `report.md` |
| 6 Storage + UI | not built yet (see [erd.md](erd.md)) | all of the above | database rows |
| 7 Evaluation | `engine/evaluate.py` | findings, `ground_truth.json` | `eval.json` |

The exact JSON formats are in [data-formats.md](data-formats.md).

## Two languages, one boundary

```mermaid
flowchart LR
    subgraph PHP["PHP side"]
        P["parser/extract.php<br/>nikic/php-parser"]
    end
    subgraph PY["Python side"]
        R["run.py"]
        E["engine/ stages 1-7"]
    end
    R -- "runs: php extract.php &lt;app&gt;" --> P
    P -- "JSON on stdout" --> E
```

PHP is parsed by a PHP library because it is the most accurate PHP parser available.
Python never reads PHP; it only reads the JSON the parser prints. This keeps the two sides
independent and testable on their own.

## Where the LLM / specialised model is allowed

| Stage | LLM or own model? | Why |
|---|---|---|
| 1 Parsing | No | Syntax is exact; an AST parser is always right about it |
| 2 Tagging | **Yes** | Meaning has to be read from names and code (e.g. "ship" is a staff action) |
| 3 State graph | No | Pure algorithm |
| 4 Rules | No | Every finding must trace back to an explicit rule |
| 5 Report | Optional | Wording only; templates are the fallback |
