"""Stage 7 (mini): compare findings with hand-written ground truth.

Only vulnerability types that the current rules can detect are scored ("in scope").
Labelled bugs of other types (e.g. PRECOND) are listed separately, so they are never
silently dropped from the record.
"""
import json
from pathlib import Path


def evaluate(findings: list[dict], ground_truth_file: str, scope_types: set[str]) -> dict:
    gt = json.loads(Path(ground_truth_file).read_text(encoding="utf-8"))["endpoints"]
    labelled = {(e["endpoint"], e["vuln_type"]) for e in gt if e["vulnerable"]}
    expected = {item for item in labelled if item[1] in scope_types}
    out_of_scope = labelled - expected
    got = {(f["endpoint"], f["vuln_type"]) for f in findings}

    tp, fp, fn = expected & got, got - expected, expected - got
    precision = len(tp) / len(got) if got else 0.0
    recall = len(tp) / len(expected) if expected else 0.0
    f1 = 2 * precision * recall / (precision + recall) if precision + recall else 0.0
    return {
        "endpoints": len(gt),
        "scored_types": sorted(scope_types),
        "expected_vulns": len(expected),
        "tp": len(tp), "fp": len(fp), "fn": len(fn),
        "precision": round(precision, 3), "recall": round(recall, 3), "f1": round(f1, 3),
        "false_positives": sorted(fp), "missed": sorted(fn),
        "out_of_scope": sorted(out_of_scope),
    }
