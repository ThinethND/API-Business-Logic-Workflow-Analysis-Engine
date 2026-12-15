"""Stage 3: Resource State Graph (RSG).

One node per (resource, state). One edge per endpoint that moves a resource between states.
Each edge carries the guards that were actually found in code, so Stage 4 can ask
"does this transition check that the record is really in from_state?"
"""
import networkx as nx

ANY = "*"  # a transition tagged with no from_state can fire from any state


def build_rsg(endpoints: list[dict], tags: dict[str, dict]) -> nx.MultiDiGraph:
    g = nx.MultiDiGraph()
    for ep in endpoints:
        tag = tags[ep["id"]]
        if not tag.get("to_state"):
            continue
        res = tag["resource"]
        src = (res, tag.get("from_state") or ANY)
        dst = (res, tag["to_state"])
        g.add_node(src, resource=res, state=src[1])
        g.add_node(dst, resource=res, state=dst[1])
        g.add_edge(
            src, dst, key=ep["id"],
            endpoint=ep["id"],
            expects_state=tag.get("from_state"),
            guards=ep["guard_kinds"],
            state_guarded="state" in ep["guard_kinds"],
        )
    return g


def transitions(g: nx.MultiDiGraph) -> list[dict]:
    return [data for _, _, data in g.edges(data=True)]


def to_dot(g: nx.MultiDiGraph, flagged: set[str]) -> str:
    """Graphviz DOT text. Red edges = transitions with a finding."""
    lines = ["digraph RSG {", "  rankdir=LR;", '  node [shape=ellipse, fontname="Helvetica"];']
    by_res: dict[str, list] = {}
    for node, data in g.nodes(data=True):
        by_res.setdefault(data["resource"], []).append(node)
    for i, (res, nodes) in enumerate(sorted(by_res.items())):
        lines.append(f'  subgraph cluster_{i} {{ label="{res}"; style=rounded;')
        for n in nodes:
            lines.append(f'    "{n[0]}:{n[1]}" [label="{n[1]}"];')
        lines.append("  }")
    for u, v, data in g.edges(data=True):
        colour = "red" if data["endpoint"] in flagged else "darkgreen"
        lines.append(f'  "{u[0]}:{u[1]}" -> "{v[0]}:{v[1]}" [label="{data["endpoint"]}", color={colour}, fontsize=9];')
    lines.append("}")
    return "\n".join(lines)
