"""Write tests/js/fixtures/reading-matcher-python.json from the normative matcher.

Brief section 5 names tests/fleurs/match.py on the speech service as normative: the browser
matcher is a port of it, and where the two disagree the port is wrong. This writes one case
per measured FLEURS pair so the JS suite is held to that module's own answers rather than to
hand-written analogues.

Run by hand after any change to either matcher:

    python3 -I scripts/generate-matcher-parity-fixture.py /www/private/speech-api
"""

import importlib.util
import json
import sys
from pathlib import Path


def load_matcher(root: Path):
    path = root / "tests" / "fleurs" / "match.py"
    spec = importlib.util.spec_from_file_location("fleurs_match", path)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)

    return module


def main() -> int:
    if len(sys.argv) != 2:
        print(__doc__)

        return 2

    root = Path(sys.argv[1])
    match = load_matcher(root)
    refs = match.load_pairs(root / "tests" / "fleurs" / "ref.tsv")
    hyps = match.load_pairs(root / "tests" / "fleurs" / "hyp.tsv")
    limits = match.Thresholds()

    cases = []

    for name in sorted(refs):
        if name not in hyps:
            continue

        words = match.board_words(refs[name])
        heard = match.heard_words(hyps[name])

        if not words or not heard:
            continue

        for reanchor in (True, False):
            run = match.match_stream(words, heard, limits, reanchor=reanchor)
            cases.append({
                "words": words,
                "heard": heard,
                "reanchor": reanchor,
                "greened": sorted(run.greened),
                "missed": sorted(run.missed),
                "cursor": run.cursor,
                "matched": run.matched,
                "dropped": run.dropped,
                "reanchors": run.reanchors,
            })

    payload = {
        "source": "speech-api tests/fleurs/match.py, the normative implementation of brief section 5",
        "limits": {
            "window": limits.window,
            "span": limits.span,
            "ratio": limits.ratio,
            "stem_floor": limits.stem_floor,
            "stems": limits.stems,
            "reanchor_after": limits.reanchor_after,
            "anchor": limits.anchor,
        },
        "cases": cases,
    }

    target = Path(__file__).resolve().parent.parent / "tests" / "js" / "fixtures" / "reading-matcher-python.json"
    target.write_text(json.dumps(payload, ensure_ascii=False, indent=1) + "\n", encoding="utf-8")
    print(f"{target}: {len(cases)} case(s)")

    return 0


if __name__ == "__main__":
    raise SystemExit(main())
