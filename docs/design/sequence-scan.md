# Sequence: scanning an API

What happens, in order, when a user scans their Laravel code.

## Today (command line)

```mermaid
sequenceDiagram
    actor U as Developer
    participant R as run.py
    participant P as extract.php
    participant T as Stage 2 tagger
    participant G as Stage 3 graph
    participant E as Stage 4 rules
    participant W as Stage 5 report
    participant V as Stage 7 evaluate

    U->>R: python run.py corpus/app --tags tags.json
    R->>P: php extract.php corpus/app
    P-->>R: endpoints + models (JSON)
    R->>T: endpoints
    T-->>R: tags (resource, action, resulting_state, id_param, is_privileged)
    R->>G: endpoints, tags, models
    G-->>R: Resource State Graph
    R->>E: endpoints, tags, models, graph, rules.yaml
    E-->>R: findings
    R->>W: findings
    W-->>R: report.md
    opt ground_truth.json exists
        R->>V: findings, ground truth
        V-->>R: TP / FP / FN, precision, recall
    end
    R-->>U: summary printed, files in out/
```

## Planned (web upload, Stage 6)

```mermaid
sequenceDiagram
    actor U as Developer
    participant UI as Vue dashboard
    participant API as Laravel backend
    participant DB as MySQL
    participant EN as Engine (run.py)

    U->>UI: Upload routes, controllers, migrations
    UI->>API: POST /scans (files)
    API->>DB: insert project, scan (queued), uploaded_files
    API->>EN: run engine on the saved files
    EN-->>API: endpoints, findings, report
    API->>DB: insert endpoints, findings, report, set scan done
    UI->>API: GET /scans/{id}
    API-->>UI: findings and report
    UI-->>U: dashboard
```
