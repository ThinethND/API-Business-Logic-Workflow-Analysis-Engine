"""Stage 2: semantic tagging of endpoints.

The LLM only says what an endpoint is MEANT to do (its business intent). It never decides
whether something is vulnerable - that is Stage 4's job, done by deterministic rules.

Two modes:
  manual - read tags from a JSON file (used now, and later as the reference for scoring the LLM)
  llm    - ask an LLM, validate the answer against TagSchema, cache it      (build 18-20 Dec)
"""
import hashlib
import json
from pathlib import Path
from typing import Literal, Optional

from pydantic import BaseModel, ValidationError


class TagSchema(BaseModel):
    resource: str
    action: Literal["read", "list", "create", "update", "delete", "transition"]
    actor: Literal["public", "any_authenticated", "owner", "admin"]
    from_state: Optional[str] = None
    to_state: Optional[str] = None
    requires_verified: bool = False


PROMPT = """You label the business intent of one Laravel API endpoint.
Do NOT judge whether it is secure. Describe only what it is meant to do.

Endpoint: {id}
Route middleware: {middleware}
Handler source:
```php
{source}
```

Answer with JSON only, matching exactly:
{{"resource": str, "action": "read|list|create|update|delete|transition",
  "actor": "public|any_authenticated|owner|admin",
  "from_state": str|null, "to_state": str|null, "requires_verified": bool}}

actor = who SHOULD be allowed to call it in a sane business ("owner" = only the user who owns the record).
from_state = the state the record must be in for this action to make sense (null if none).
"""

CACHE_DIR = Path(__file__).resolve().parent.parent / "out" / "llm_cache"


def tag_manual(endpoints: list[dict], tags_file: str) -> dict[str, dict]:
    raw = json.loads(Path(tags_file).read_text())
    tags = {}
    for ep in endpoints:
        if ep["id"] not in raw:
            raise KeyError(f"No manual tag for {ep['id']}")
        tags[ep["id"]] = TagSchema(**raw[ep["id"]]).model_dump()
    return tags


def call_llm(prompt: str) -> str:
    """Swap this for whichever provider you use. Keep temperature 0 for repeatability."""
    import anthropic  # pip install anthropic ; needs ANTHROPIC_API_KEY

    client = anthropic.Anthropic()
    msg = client.messages.create(
        model="claude-haiku-4-5",
        max_tokens=300,
        temperature=0,
        messages=[{"role": "user", "content": prompt}],
    )
    return msg.content[0].text


def tag_llm(endpoints: list[dict], retries: int = 2) -> dict[str, dict]:
    CACHE_DIR.mkdir(parents=True, exist_ok=True)
    tags = {}
    for ep in endpoints:
        prompt = PROMPT.format(
            id=ep["id"], middleware=ep["middleware"], source=(ep.get("facts") or {}).get("source", "")
        )
        cache = CACHE_DIR / (hashlib.sha256(prompt.encode()).hexdigest()[:16] + ".json")
        if cache.exists():
            tags[ep["id"]] = json.loads(cache.read_text())
            continue
        last_error = None
        for _ in range(retries + 1):
            text = call_llm(prompt).strip().removeprefix("```json").removesuffix("```").strip()
            try:
                tag = TagSchema(**json.loads(text)).model_dump()
                break
            except (json.JSONDecodeError, ValidationError) as e:
                last_error = e
        else:
            raise RuntimeError(f"LLM gave invalid tags for {ep['id']}: {last_error}")
        cache.write_text(json.dumps(tag, indent=2))
        tags[ep["id"]] = tag
    return tags
