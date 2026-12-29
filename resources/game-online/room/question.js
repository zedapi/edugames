const SHORT_TEXT = 16;
const MID_TEXT = 60;
const SHORT_OPTION = 5;
const WORDS_OPTION = 18;
const LONGEST_WORD = 10;
const VERDICT_ROOM = 40;

const SUM_TEXT = 40;
const TEXT_STEPS = ["sum", "mid", "text"];

const BLANK = { text: "short", options: "short", count: 4, picture: false, line: true };

const longest = (texts) => Math.max(0, ...texts.map((text) => [...text].length));

export function shapeOf(question) {
    if (!question) {
        return BLANK;
    }
    const options = question.options.map(String);
    const text = longest([question.text]);
    const option = longest(options);
    const word = longest(options.flatMap((value) => value.split(/\s+/)));
    return {
        text: text <= SHORT_TEXT ? "short" : text <= MID_TEXT ? "mid" : "text",
        options: option <= SHORT_OPTION ? "short" : option <= WORDS_OPTION && word <= LONGEST_WORD ? "words" : "long",
        count: options.length,
        picture: !!question.imageUrl || question.imageUnavailable,
        line: text <= SHORT_TEXT || (text <= SUM_TEXT && !/\p{L}{2}/u.test(question.text)),
    };
}

export function createQuestion({ root, answers, fitOnAir = null }) {
    const match = root.querySelector("[data-match]");
    const stage = root.querySelector("[data-stage]");
    const panel = root.querySelector("[data-panel]");
    const body = root.querySelector("[data-body]");
    const side = root.querySelector("[data-side-box]");
    const text = root.querySelector("[data-question-text]");
    const picture = root.querySelector("[data-picture-box]");
    const image = root.querySelector("[data-picture-image]");
    const missing = root.querySelector("[data-picture-missing]");
    const scrollers = [body, side, text, answers.box];
    let shape = BLANK;
    let shown = "";
    let source = "";

    function spills(node) {
        if (node.scrollHeight > node.clientHeight + 1) {
            return true;
        }
        const end = node.getBoundingClientRect().bottom - parseFloat(getComputedStyle(node).paddingBottom);
        return (node === body || node === side) && answers.box.getBoundingClientRect().bottom > end + 1;
    }

    const scrolls = (node) => ["auto", "scroll"].includes(getComputedStyle(node).overflowY) && spills(node);
    const scroller = () => scrollers.find(scrolls);

    function keepOneLine() {
        TEXT_STEPS.forEach((step) => {
            if (shape.line && text.offsetHeight > parseFloat(getComputedStyle(text).fontSize) * 1.8) {
                match.dataset.text = step;
            }
        });
    }

    function showPicture(question) {
        const url = question?.imageUnavailable ? "" : question?.imageUrl || "";
        picture.hidden = !shape.picture;
        if (url === source && !question?.imageUnavailable) {
            return;
        }
        source = url;
        image.hidden = !url;
        missing.hidden = !!url || !shape.picture;
        if (url) {
            image.src = url;
        } else {
            image.removeAttribute("src");
        }
    }

    image.addEventListener("error", () => {
        if (source) {
            image.hidden = true;
            missing.hidden = false;
        }
    });

    function measure() {
        match.dataset.text = shape.text;
        match.dataset.options = shape.options;
        match.dataset.count = String(shape.count);
        match.toggleAttribute("data-picture", shape.picture);
        match.removeAttribute("data-stack");
        match.removeAttribute("data-split");
        match.removeAttribute("data-tight");
        stage.removeAttribute("data-strip");
        if (!match.clientHeight) {
            return;
        }
        if (fitOnAir) {
            fitOnAir(match);
            return;
        }
        if (shape.options !== "long" && answers.brokenWords()) {
            match.dataset.options = "long";
        }
        if (answers.brokenWords()) {
            match.toggleAttribute("data-stack", true);
        }
        keepOneLine();
        if (scroller()) {
            match.toggleAttribute("data-split", true);
        }
        if (stage.clientHeight < stageLeast()) {
            stage.toggleAttribute("data-strip", true);
        }
        if (scroller()) {
            match.toggleAttribute("data-tight", true);
        }
        follow();
    }

    const stageLeast = () => parseFloat(getComputedStyle(stage).getPropertyValue("--og-stage-least")) || 0;

    function follow() {
        const node = scroller();
        panel.toggleAttribute("data-more", node === body && node.scrollTop + node.clientHeight < node.scrollHeight - 12);
    }

    function toTop() {
        scrollers.forEach((node) => {
            node.scrollTop = 0;
        });
    }

    body.addEventListener("scroll", follow, { passive: true });

    return {
        toTop,
        measure() {
            answers.showVerdict(0);
            measure();
            if (fitOnAir) {
                return;
            }
            const [asked, given, frame] = [text, answers.box, body].map((node) => node.getBoundingClientRect());
            const above = given.right > asked.left && given.left < asked.right && given.top - asked.bottom >= VERDICT_ROOM;
            const free = above ? given.top - asked.bottom : frame.bottom - given.bottom;
            answers.showVerdict(free >= VERDICT_ROOM && !scroller() ? free : 0, above);
        },
        reveal: () => answers.reveal(scrollers.find((node) => node.contains(answers.box) && scrolls(node))),
        render(question, language) {
            shape = shapeOf(question);
            text.lang = language;
            text.textContent = question?.text || "";
            showPicture(question);
            const key = question ? String(question.seq) : "";
            if (key !== shown) {
                shown = key;
                toTop();
            }
        },
    };
}
