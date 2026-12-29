# Database design (Stage 6)

Status: **designed, not built yet.** Stage 6 stores scan history so a user can upload code,
see findings in the dashboard, and compare scans of the same project over time.

Each table maps to a file the engine already writes, so adding the database later does not
change any analysis code: Stage 6 just saves the same results as rows instead of files.

## Entity–relationship diagram

```mermaid
erDiagram
    PROJECTS ||--o{ SCANS : has
    SCANS ||--o{ UPLOADED_FILES : contains
    SCANS ||--o{ ENDPOINTS : found
    SCANS ||--o{ FINDINGS : produced
    ENDPOINTS ||--o{ FINDINGS : "is flagged by"
    SCANS ||--o| REPORTS : generates

    PROJECTS {
        bigint id PK
        string name
        text description
        timestamp created_at
    }
    SCANS {
        bigint id PK
        bigint project_id FK
        string status "queued, running, done, failed"
        string tagger "manual, llm, model"
        string rules_version
        int endpoint_count
        int finding_count
        json models "models.json"
        json lifecycles "lifecycles.json"
        timestamp started_at
        timestamp finished_at
    }
    UPLOADED_FILES {
        bigint id PK
        bigint scan_id FK
        string relative_path "app/Http/Controllers/OrderController.php"
        string sha256
        int size_bytes
    }
    ENDPOINTS {
        bigint id PK
        bigint scan_id FK
        string route_id "POST /orders/{order}/ship"
        string http_method
        string path
        string handler "OrderController@ship"
        string source_file
        int start_line
        json middleware
        json guard_kinds
        json checked_states
        json tags "Stage 2 output"
    }
    FINDINGS {
        bigint id PK
        bigint scan_id FK
        bigint endpoint_id FK
        string rule_id "BOLA-01"
        string vuln_type "BOLA, BFLA, WORKFLOW"
        string cwe "CWE-639"
        string owasp "API1:2023"
        string severity "high, medium, low"
        json evidence
        text explanation
        text suggested_fix
    }
    REPORTS {
        bigint id PK
        bigint scan_id FK
        string format "markdown, html, pdf"
        longtext content
        timestamp created_at
    }
```

## Tables

| Table | One row is… | Filled from |
|---|---|---|
| `projects` | An API the user wants to analyse (e.g. "My shop API") | The upload form |
| `scans` | One run of the engine on one upload | `run.py` summary, `models.json`, `lifecycles.json` |
| `uploaded_files` | One file the user uploaded for that scan | Stage 0 (direct file upload, as agreed with the supervisor) |
| `endpoints` | One API endpoint found in that scan | `endpoints.json` + `tags.json` |
| `findings` | One vulnerability the rules found | `findings.json` + Stage 5 explanation |
| `reports` | The generated report for a scan | `report.md` |

## Design decisions

- **JSON columns** for lists and nested data (middleware, guards, tags, evidence). They are only
  displayed, never filtered on, so splitting them into extra tables would add joins for no benefit.
- **`findings.endpoint_id` and `findings.scan_id` both stored**: a scan's findings can be listed
  without joining through `endpoints`.
- **`uploaded_files.sha256`**: shows whether a file changed between two scans of the same project.
- Compared with the Implementation Guide (5 tables), `uploaded_files` is added because the
  supervisor asked for direct file upload in Stage 0.
