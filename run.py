"""Run the whole pipeline.

    python run.py corpus/vulnshop --tags tags/vulnshop_manual_tags.json
    python run.py corpus/vulnshop --llm          # once Stage 2 LLM tagging is wired up
"""
import argparse
import json
from pathlib import Path

from engine.evaluate import evaluate
from engine.stage1_parse import parse_app
from engine.stage2_tag import tag_llm, tag_manual
from engine.stage3_graph import build_rsg, to_dot
from engine.stage4_rules import load_rules, run_rules
from engine.stage5_report import render_markdown

ROOT = Path(__file__).resolve().parent


def main():
    ap = argparse.ArgumentParser(description="API Business-Logic & Workflow Analysis Engine (POC)")
    ap.add_argument("app", help="folder containing routes/api.php and app/Http/Controllers")
    ap.add_argument("--tags", help="manual tags JSON (Stage 2 stand-in)")
    ap.add_argument("--llm", action="store_true", help="use the LLM tagger for Stage 2")
    ap.add_argument("--rules", default=str(ROOT / "rules" / "rules.yaml"))
    ap.add_argument("--out", default=str(ROOT / "out"))
    args = ap.parse_args()
    if not args.llm and not args.tags:
        ap.error("give --tags FILE or --llm")

    out = Path(args.out)
    out.mkdir(parents=True, exist_ok=True)
    app_name = Path(args.app).name

    endpoints = parse_app(args.app)                                     # Stage 0-1
    (out / "endpoints.json").write_text(json.dumps(endpoints, indent=2))

    tags = tag_llm(endpoints) if args.llm else tag_manual(endpoints, args.tags)   # Stage 2
    (out / "tags.json").write_text(json.dumps(tags, indent=2))

    rsg = build_rsg(endpoints, tags)                                    # Stage 3
    findings = run_rules(endpoints, tags, rsg, load_rules(args.rules))  # Stage 4
    (out / "findings.json").write_text(json.dumps(findings, indent=2))
    (out / "rsg.dot").write_text(to_dot(rsg, {f["endpoint"] for f in findings}))

    (out / "report.md").write_text(render_markdown(app_name, findings, len(endpoints)))  # Stage 5

    print(f"{len(endpoints)} endpoints, {rsg.number_of_edges()} state transitions, {len(findings)} findings\n")
    for f in findings:
        print(f"  [{f['severity']:6}] {f['vuln_type']:8} {f['endpoint']:34} {f['rule_id']}")

    gt = Path(args.app) / "ground_truth.json"
    if gt.exists():                                                     # Stage 7 (mini)
        result = evaluate(findings, str(gt))
        (out / "eval.json").write_text(json.dumps(result, indent=2))
        print(f"\nvs ground truth: TP={result['tp']} FP={result['fp']} FN={result['fn']}  "
              f"precision={result['precision']} recall={result['recall']} F1={result['f1']}")
        for item in result["false_positives"]:
            print("  false positive:", item)
        for item in result["missed"]:
            print("  missed:", item)


if __name__ == "__main__":
    main()
