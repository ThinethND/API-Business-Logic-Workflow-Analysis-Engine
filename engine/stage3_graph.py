"""Stage 3: Resource State Graph (RSG).

For each resource (Order, Subscription, ...) we build its lifecycle as a directed graph:
  nodes = the states the resource can be in      (from the migration enum, plus any tagged states)
  edges = endpoints that move it between states  (one edge per allowed starting state)

Where each edge starts is decided by evidence, never guessed silently (Guide 9.5):
  * the endpoint's own code checks the state (e.g. status !== 'paid')  -> edge only from 'paid'
                                                                          confidence = "code"
  * the endpoint checks nothing                                         -> edge from EVERY other
                                                                          state, because the code
                                                                          really allows that
                                                                          confidence = "none"
  * the resource has no known state list                                -> edge from "*" (any)

So the graph shows what the code actually PERMITS. Stage 4 then flags transitions whose
code permits them from any state.
"""
import networkx as nx

ANY = "*"
NEW = "(new)"


def _states_for(resource: str, models: dict, tags: dict) -> list[str]:
    """Known states for a resource, in lifecycle order where the migration gives one."""
    states = list((models.get(resource) or {}).get("states") or [])
    for tag in tags.values():
        s = tag.get("resulting_state")
        if tag["resource"] == resource and s and s not in states:
            states.append(s)
    return states


def build_rsg(endpoints: list[dict], tags: dict[str, dict], models: dict[str, dict]) -> nx.MultiDiGraph:
    g = nx.MultiDiGraph()
    resources = sorted({t["resource"] for t in tags.values() if t.get("resulting_state")})

    for res in resources:
        model = models.get(res) or {}
        states = _states_for(res, models, tags)
        for i, s in enumerate(states):
            g.add_node((res, s), resource=res, state=s, order=i,
                       initial=(s == model.get("initial_state")))

    for ep in endpoints:
        tag = tags[ep["id"]]
        target = tag.get("resulting_state")
        if not target:
            continue
        res = tag["resource"]
        states = _states_for(res, models, tags)

        if tag["action"] == "create":
            sources, confidence = [NEW], "create"
        elif ep["checked_states"]:
            sources, confidence = [s for s in ep["checked_states"] if s != target], "code"
        elif states:
            sources, confidence = [s for s in states if s != target], "none"
        else:
            sources, confidence = [ANY], "none"

        for src in sources:
            if (res, src) not in g:
                g.add_node((res, src), resource=res, state=src, order=-1, initial=False)
            g.add_edge((res, src), (res, target), key=ep["id"],
                       endpoint=ep["id"], from_state=src, to_state=target,
                       confidence=confidence, state_guarded="state" in ep["guard_kinds"])
    return g


def transition_info(g: nx.MultiDiGraph) -> dict[str, dict]:
    """Per endpoint: which states the code lets it fire from, and how we know."""
    info: dict[str, dict] = {}
    for _, _, d in g.edges(data=True):
        item = info.setdefault(d["endpoint"], {
            "to_state": d["to_state"], "can_fire_from": [],
            "confidence": d["confidence"], "state_guarded": d["state_guarded"],
        })
        item["can_fire_from"].append(d["from_state"])
    return info


def lifecycles(g: nx.MultiDiGraph) -> dict[str, dict]:
    """JSON-friendly summary per resource (the Guide 9.6 output)."""
    out: dict[str, dict] = {}
    for node, d in sorted(g.nodes(data=True), key=lambda x: (x[1]["resource"], x[1]["order"])):
        res = out.setdefault(d["resource"], {"states": [], "initial_state": None, "transitions": []})
        res["states"].append(d["state"])
        if d["initial"]:
            res["initial_state"] = d["state"]
    for u, v, d in g.edges(data=True):
        out[u[0]]["transitions"].append(
            {"endpoint": d["endpoint"], "from": d["from_state"], "to": d["to_state"], "confidence": d["confidence"]}
        )
    return out


def to_dot(g: nx.MultiDiGraph, flagged: set[str]) -> str:
    """Graphviz DOT text. Red = a transition with a finding; double circle = initial state."""
    lines = ["digraph RSG {", "  rankdir=LR;", '  node [shape=ellipse, fontname="Helvetica"];']
    by_res: dict[str, list] = {}
    for node, data in g.nodes(data=True):
        by_res.setdefault(data["resource"], []).append((node, data))
    for i, (res, nodes) in enumerate(sorted(by_res.items())):
        lines.append(f'  subgraph cluster_{i} {{ label="{res}"; style=rounded;')
        for n, d in sorted(nodes, key=lambda x: x[1]["order"]):
            shape = ', shape=doublecircle' if d["initial"] else ""
            lines.append(f'    "{n[0]}:{n[1]}" [label="{n[1]}"{shape}];')
        lines.append("  }")
    for u, v, d in g.edges(data=True):
        colour = "red" if d["endpoint"] in flagged else "darkgreen"
        style = "dashed" if d["confidence"] == "none" else "solid"
        lines.append(f'  "{u[0]}:{u[1]}" -> "{v[0]}:{v[1]}" '
                     f'[label="{d["endpoint"]}", color={colour}, style={style}, fontsize=9];')
    lines.append("}")
    return "\n".join(lines)
