import { bindPressFeedback } from "../js/lib/press-feedback.js";

bindPressFeedback(document.querySelector("[data-online-entry]"), "button, a[data-press]");
