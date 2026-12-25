"""Stage 2: semantic tagging of endpoints.

The tagger only says what an endpoint is MEANT to do (its business meaning). It never decides
whether something is vulnerable - that is Stage 4's job, done by deterministic rules.

The tag format follows the Implementation Guide, section 8.6:
    resource         which model it acts on                 "Order"
    action           create | read | update-state | delete  "update-state"
    resulting_state  state the record ends up in, or null    "shipped"
    id_param         route parameter naming the record       "order"  (null if none)
    is_privileged    should only staff/admins call it?       true

Modes:
  manual - read tags from a JSON file (used now, and later as the reference for scoring taggers)
  llm    - ask an LLM, validate the answer against EndpointTag, cache it
  (later) model - the fine-tuned specialised model
"""
import hashlib
import json
from pathlib import Path
from typing import Literal, Optional

from pydantic import BaseModel, ValidationError

TAG_FORMAT_VERSION = "2"   # bump when EndpointTag changes; old cached/labelled tags are then invalid


class EndpointTag(BaseModel):
    resource: str
    action: Literal["create", "read", "update-state", "delete"]
    resulting_state: Optional[str] = None
    id_param: Optional[str] = None
    is_privileged: bool = False


PROMPT = """You label the business meaning of one Laravel API endpoint.
Do NOT judge whether it is secure. Describe only what it is meant to do.

Endpoint: {id}
Route middleware: {middleware}
Handler source:
```php
{source}
```

Answer with JSON only, matching exactly:
{{"resource": str, "action": "create|read|update-state|delete",
  "resulting_state": str|null, "id_param": str|null, "is_privileged": bool}}

resource        = the model the endpoint acts on, singular, e.g. "Order".
action          = "update-state" when it changes the record's status/state field; listing counts as "read".
resulting_state = the status value the record ends up in, or null if the status does not change.
id_param        = the route parameter that identifies the record (e.g. "order" for /orders/{{order}}), or null.
is_privileged   = true if, in a sensible business, only staff/admins should be allowed to do this.
"""

CACHE_DIR = Path(__file__).resolve().parent.parent / "out" / "llm_cache"


def tag_manual(endpoints: list[dict], tags_file: str) -> dict[str, dict]:
    raw = json.loads(Path(tags_file).read_text(encoding="utf-8"))
    tags = {}
    for ep in endpoints:
        if ep["id"] not in raw:
            raise KeyError(f"No manual tag for {ep['id']} in {tags_file}")
        tags[ep["id"]] = EndpointTag(**raw[ep["id"]]).model_dump()
    return tags


def call_llm(prompt: str) -> str:
    """Swap this for whichever provider you use (Groq, Gemini, Ollama). Keep temperature 0."""
    raise NotImplementedError(
        "No LLM provider configured yet. Choose Groq, Gemini or Ollama and implement call_llm()."
    )


def tag_llm(endpoints: list[dict], retries: int = 2) -> dict[str, dict]:
    CACHE_DIR.mkdir(parents=True, exist_ok=True)
    tags = {}
    for ep in endpoints:
        prompt = PROMPT.format(
            id=ep["id"], middleware=ep["middleware"], source=(ep.get("facts") or {}).get("source", "")
        )
        key = f"v{TAG_FORMAT_VERSION}|{prompt}"
        cache = CACHE_DIR / (hashlib.sha256(key.encode()).hexdigest()[:16] + ".json")
        if cache.exists():
            tags[ep["id"]] = json.loads(cache.read_text(encoding="utf-8"))
            continue
        last_error = None
        for _ in range(retries + 1):
            text = call_llm(prompt).strip().removeprefix("```json").removesuffix("```").strip()
            try:
                tag = EndpointTag(**json.loads(text)).model_dump()
                break
            except (json.JSONDecodeError, ValidationError) as e:
                last_error = e
        else:
            raise RuntimeError(f"LLM gave invalid tags for {ep['id']}: {last_error}")
        cache.write_text(json.dumps(tag, indent=2), encoding="utf-8")
        tags[ep["id"]] = tag
    return tags
