export const JEOPARDY_SECTIONS = Object.freeze({
  title: 0,
  description: 1,
  grade: 2,
  cover: 3,
  language: 4,
  subject: 5,
  visibility: 6,
  board: 7,
  categories: 8,
  cells: 9,
});

const CELL_CONTROLS = Object.freeze({ cell: 0, prompt: 0, image: 0, caption: 1, answer: 2 });

const TITLE_MIN = 3;
const TITLE_MAX = 150;
const DESCRIPTION_MIN = 20;
const DESCRIPTION_MAX = 300;
const CATEGORY_MAX = 120;
const PROMPT_MAX = 2000;
const CAPTION_MAX = 255;
const ANSWER_MAX = 2000;

const text = (value) => String(value ?? "");
const length = (value) => Array.from(text(value)).length;

export const jeopardyCategoryName = (value) => text(value).trim().replace(/\s+/gu, " ");

export const jeopardyCategoryKey = (value) => jeopardyCategoryName(value).toLowerCase();

export const jeopardySlot = (categoryIndex, level) => `${categoryIndex}:${level}`;

export const jeopardyFieldTarget = (name, key = name, control = 0) => ({
  key,
  order: [JEOPARDY_SECTIONS[name], -1, control],
  target: { type: "field", name },
});

export const jeopardyCategoryTarget = (index) => ({
  key: `category.${index}`,
  order: [JEOPARDY_SECTIONS.categories, index, 0],
  target: { type: "category", index },
});

export const jeopardyCellTarget = (categoryIndex, level, columns, control, key = null) => {
  const slot = jeopardySlot(categoryIndex, level);

  return {
    key: key || `cell.${slot}.${control}`,
    order: [JEOPARDY_SECTIONS.cells, (level - 1) * Math.max(1, columns) + categoryIndex, CELL_CONTROLS[control] ?? 0],
    target: { type: "slot", slot, control },
  };
};

function questionErrors(question, translate) {
  const errors = [];
  const isImage = question.content_type === "image";

  if (isImage) {
    if (text(question.temp_image_id).trim() === "" && text(question.existing_media_id).trim() === "") {
      errors.push(["image", translate("image_required")]);
    }
  } else if (text(question.content).trim() === "") {
    errors.push(["prompt", translate("question_required")]);
  } else if (length(question.content) > PROMPT_MAX) {
    errors.push(["prompt", translate("prompt_max", { max: PROMPT_MAX })]);
  }

  if (length(question.image_caption) > CAPTION_MAX) {
    errors.push(["caption", translate("caption_max", { max: CAPTION_MAX })]);
  }

  if (text(question.answer_text).trim() === "") {
    errors.push(["answer", translate("answer_required")]);
  } else if (length(question.answer_text) > ANSWER_MAX) {
    errors.push(["answer", translate("answer_max", { max: ANSWER_MAX })]);
  }

  return errors;
}

export function collectJeopardyErrors(input = {}, translate = (key) => key) {
  const entries = [];
  const add = (target, message) => {
    entries.push({ ...target, message });
  };

  const title = text(input.title).trim();
  if (title === "") {
    add(jeopardyFieldTarget("title"), translate("title_required"));
  } else if (length(title) < TITLE_MIN) {
    add(jeopardyFieldTarget("title"), translate("title_min"));
  } else if (length(title) > TITLE_MAX) {
    add(jeopardyFieldTarget("title"), translate("title_max", { max: TITLE_MAX }));
  }

  const description = text(input.description).trim();
  if (description === "") {
    add(jeopardyFieldTarget("description"), translate("description_required"));
  } else if (length(description) < DESCRIPTION_MIN) {
    add(jeopardyFieldTarget("description"), translate("description_min", { min: DESCRIPTION_MIN }));
  } else if (length(description) > DESCRIPTION_MAX) {
    add(jeopardyFieldTarget("description"), translate("description_max", { max: DESCRIPTION_MAX }));
  }

  if (Number(input.gradeCount || 0) < 1 && text(input.gradeOther).trim() === "") {
    add(jeopardyFieldTarget("grade"), translate("grade_required"));
  }

  if (input.coverUploading) {
    add(jeopardyFieldTarget("cover", "uploads"), translate("uploading"));
  }

  const language = text(input.language).trim();
  const languageCodes = Array.isArray(input.languageCodes) ? input.languageCodes.map(String) : null;
  if (language === "" || (languageCodes && languageCodes.length > 0 && !languageCodes.includes(language))) {
    add(jeopardyFieldTarget("language"), translate("language_required"));
  }

  const subjectId = text(input.subjectId).trim();
  const subjectIds = Array.isArray(input.subjectIds) ? input.subjectIds.map(String) : null;
  if (subjectId === "") {
    add(jeopardyFieldTarget("subject"), translate("subject_required"));
  } else if (subjectIds && Number(input.gradeCount || 0) > 0 && !subjectIds.includes(subjectId)) {
    add(jeopardyFieldTarget("subject"), translate("subject_grade"));
  }

  const categories = Array.isArray(input.categories) ? input.categories : [];
  const columns = categories.length;
  const rows = Math.max(0, Math.floor(Number(input.rows || 0)));
  const minCategories = Number(input.minCategories || 0);
  const maxCategories = Number(input.maxCategories || 0);
  const maxCells = Number(input.maxCells || 0);

  if (columns < minCategories) {
    add(jeopardyFieldTarget("board", "categories.min"), translate("min_categories_required", { count: minCategories }));
  } else if (maxCategories > 0 && columns > maxCategories) {
    add(jeopardyFieldTarget("board", "categories.max"), translate("max_categories_reached", { count: maxCategories }));
  }

  if (maxCells > 0 && columns * rows > maxCells) {
    add(jeopardyFieldTarget("board", "board.max", 1), translate("plan_limit_reached", { max: maxCells }));
  }

  const seen = new Set();
  categories.forEach((category, index) => {
    const name = jeopardyCategoryName(category);
    const key = jeopardyCategoryKey(category);

    if (name === "") {
      add(jeopardyCategoryTarget(index), translate("category_required"));
    } else if (length(name) > CATEGORY_MAX) {
      add(jeopardyCategoryTarget(index), translate("category_max", { max: CATEGORY_MAX }));
    } else if (seen.has(key)) {
      add(jeopardyCategoryTarget(index), translate("category_duplicate"));
    }

    seen.add(key);
  });

  const questionAt = typeof input.questionAt === "function" ? input.questionAt : () => null;
  let incomplete = false;

  for (let level = 1; level <= rows; level += 1) {
    for (let index = 0; index < columns; index += 1) {
      const question = questionAt(index, level);

      if (!question) {
        if (!incomplete) {
          incomplete = true;
          add(jeopardyCellTarget(index, level, columns, "cell", "board.incomplete"), translate("complete_board"));
        }

        continue;
      }

      questionErrors(question, translate).forEach(([control, message]) => {
        add(jeopardyCellTarget(index, level, columns, control), message);
      });
    }
  }

  return entries;
}

const CELL_FIELDS = Object.freeze({
  prompt: "prompt",
  caption: "caption",
  answer: "answer",
  image: "image",
  temp_image_uuid: "image",
  temp_image_id: "image",
  existing_media_uuid: "image",
  existing_media_id: "image",
});

export function jeopardyServerTarget(key, context = {}) {
  const name = String(key ?? "");
  const categories = Array.isArray(context.categories) ? context.categories : [];
  const rows = Math.max(0, Math.floor(Number(context.rows || 0)));
  const pointStep = Math.max(1, Number(context.pointStep || 1));

  if (["title", "description", "language", "visibility"].includes(name)) {
    return jeopardyFieldTarget(name);
  }

  if (name === "subject_id") {
    return jeopardyFieldTarget("subject");
  }

  if (name === "grade_id" || name === "grade_ids" || /^grade_ids\.\d+$/.test(name)) {
    return jeopardyFieldTarget("grade");
  }

  if (/^(cover_image|cover_media_(uuid|id)|existing_cover_media_(uuid|id)|remove_cover_image)$/.test(name)) {
    return jeopardyFieldTarget("cover");
  }

  if (["board_rows", "point_step", "categories", "questions"].includes(name)) {
    return jeopardyFieldTarget("board");
  }

  const categoryMatch = name.match(/^categories\.(\d+)$/);
  if (categoryMatch) {
    const index = Number(categoryMatch[1]);

    return index < categories.length ? jeopardyCategoryTarget(index) : jeopardyFieldTarget("board");
  }

  const questionMatch = name.match(/^questions\.(\d+)\.([a-z_]+)/);
  if (!questionMatch) {
    return null;
  }

  const posted = Array.isArray(context.postedSlots) ? context.postedSlots[Number(questionMatch[1])] : null;
  if (!posted || typeof posted !== "object") {
    return null;
  }

  const postedName = jeopardyCategoryName(posted.category);
  let categoryIndex = categories.findIndex((category) => jeopardyCategoryName(category) === postedName);
  if (categoryIndex < 0) {
    categoryIndex = categories.findIndex((category) => jeopardyCategoryKey(category) === jeopardyCategoryKey(postedName));
  }

  const level = Math.round(Number(posted.points || 0) / pointStep);
  if (categoryIndex < 0 || level < 1 || level > rows) {
    return null;
  }

  return jeopardyCellTarget(categoryIndex, level, categories.length, CELL_FIELDS[questionMatch[2]] || "cell");
}
