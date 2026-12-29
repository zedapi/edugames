const SIZES = [120, 104, 92, 80, 72, 64, 58, 52, 46, 42, 38, 34, 31, 28, 25, 22];
const OPTION_SHARE = 0.72;
const SMALLEST = 22;

export function fitBroadcastQuestion(match) {
  const card = match.querySelector('[data-part="question"]');
  const side = card.querySelector("[data-side-box]");
  const { paddingTop, paddingBottom } = getComputedStyle(card);
  const room = card.clientHeight - parseFloat(paddingTop) - parseFloat(paddingBottom);
  const texts = [...match.querySelectorAll("[data-question-text], [data-answer-text]")];
  const tallEnough = () => side.getBoundingClientRect().height <= room;
  const wideEnough = () => texts.every((text) => text.scrollWidth <= text.clientWidth);

  const fits = (size, breakWords) => {
    match.style.setProperty("--live-question", `${size}px`);
    match.style.setProperty(
      "--live-option",
      `${Math.max(SMALLEST, Math.round(size * OPTION_SHARE))}px`,
    );
    match.toggleAttribute("data-live-breaks", breakWords);

    return tallEnough() && (breakWords || wideEnough());
  };

  if (!SIZES.some((size) => fits(size, false))) {
    SIZES.some((size) => fits(size, true));
  }
}
