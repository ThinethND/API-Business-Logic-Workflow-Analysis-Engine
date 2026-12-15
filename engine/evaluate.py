"""Stage 7 (mini): compare findings with hand-written ground truth."""
import json
from pathlib import Path


def evaluate(findings: list[dict], ground_truth_file: str) -> dict:
    gt = json.loads(Path(ground_truth_file).read_text())["endpoints"]
    expected = {(e["endpoint"], e["vuln_type"]) for e in gt if e["vulnerable"]}
    got = {(f["endpoint"], f["vuln_type"]) for f in findings}

    tp, fp, fn = expected & got, got - expected, expected - got
    precision = len(tp) / len(got) if got else 0.0
    recall = len(tp) / len(expected) if expected else 0.0
    f1 = 2 * precision * recall / (precision + recall) if precision + recall else 0.0
    return {
        "endpoints": len(gt),
        "expected_vulns": len(expected),
        "tp": len(tp), "fp": len(fp), "fn": len(fn),
        "precision": round(precision, 3), "recall": round(recall, 3), "f1": round(f1, 3),
        "false_positives": sorted(fp), "missed": sorted(fn),
    }
