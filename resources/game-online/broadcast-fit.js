const SIZES = [104, 92, 80, 72, 64, 58, 52, 46, 42, 38, 34, 31, 28, 25, 22];
const OPTION_SHARE = 0.72;
const SMALLEST = 22;

export function fitBroadcastQuestion(card) {
  const texts = [
    card.querySelector(".question-text"),
    ...card.querySelectorAll(".answer-value"),
  ];
  const answers = card.querySelector(".answers-grid");
  const floor = () => card.getBoundingClientRect().bottom - parseFloat(getComputedStyle(card).paddingBottom);
  const tallEnough = () => answers.getBoundingClientRect().bottom <= floor() + 0.5;
  const wideEnough = () => texts.every((text) => text.scrollWidth <= text.clientWidth);

  const fits = (size, breakWords) => {
    card.style.setProperty("--live-question", `${size}px`);
    card.style.setProperty(
      "--live-option",
      `${Math.max(SMALLEST, Math.round(size * OPTION_SHARE))}px`,
    );
    card.classList.toggle("is-breaking-words", breakWords);

    return tallEnough() && (breakWords || wideEnough());
  };

  if (!SIZES.some((size) => fits(size, false))) {
    SIZES.some((size) => fits(size, true));
  }
}
