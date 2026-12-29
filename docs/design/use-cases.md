# Use cases

## Actors

| Actor | Who |
|---|---|
| **Developer** | Builds a Laravel API and wants to find business-logic bugs before release |
| **Security reviewer** | Reviews an API someone else wrote |
| **Researcher** (this project) | Runs the engine on benchmark apps and measures accuracy |

## Use-case diagram

```mermaid
flowchart LR
    DEV(["Developer"])
    SEC(["Security reviewer"])
    RES(["Researcher"])

    subgraph SYS["Business-Logic Workflow Analysis Engine"]
        UC1["Upload API code"]
        UC2["Run a scan"]
        UC3["View findings and evidence"]
        UC4["Read report with fixes"]
        UC5["Compare scans over time"]
        UC6["View resource lifecycles"]
        UC7["Evaluate against ground truth"]
        UC8["Compare taggers"]
    end

    DEV --> UC1
    DEV --> UC2
    DEV --> UC3
    DEV --> UC4
    DEV --> UC5
    SEC --> UC2
    SEC --> UC3
    SEC --> UC6
    RES --> UC2
    RES --> UC7
    RES --> UC8
```

## Main use cases

| ID | Use case | Status |
|---|---|---|
| UC1 | Upload API code (routes, controllers, migrations) | CLI folder path today; upload page in Stage 6 |
| UC2 | Run a scan | ✅ `python run.py` |
| UC3 | View findings with evidence (which check is missing, where) | ✅ `findings.json` |
| UC4 | Read a report with explanation and suggested fix | ✅ `report.md` (templates) |
| UC5 | Compare scans of the same project over time | Stage 6 |
| UC6 | View each resource's lifecycle (states and transitions) | ✅ `lifecycles.json`, `rsg.dot` |
| UC7 | Evaluate the engine against labelled ground truth | ✅ `eval.json` |
| UC8 | Compare taggers: manual vs LLM vs specialised model | Planned (model track) |
