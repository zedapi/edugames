"use strict";

function buildQuestionPayload(question, seq, shuffle) {
  var options = question.options.slice();
  var isCompareQuestion =
    options.length === 3 &&
    options.indexOf("<") !== -1 &&
    options.indexOf("=") !== -1 &&
    options.indexOf(">") !== -1;
  if (options.indexOf(question.correct) === -1) {
    options.unshift(question.correct);
  }

  if (options.length > 4) {
    var rest = options.filter(function (item) {
      return item !== question.correct;
    });
    shuffle(rest);
    options = [question.correct].concat(rest.slice(0, 3));
  }

  options = Array.from(new Set(options));
  if (isCompareQuestion) {
    options = ["<", "=", ">"];
  } else {
    shuffle(options);
  }

  var correctIndex = options.indexOf(question.correct);
  if (correctIndex < 0) {
    options[0] = question.correct;
    correctIndex = 0;
  }

  return {
    seq: seq,
    qid: question.id,
    question: question.text,
    options: options,
    correctIndex: correctIndex,
    imageUrl: String(question.imageUrl || "").trim(),
    imageUnavailable: Boolean(question.imageUnavailable),
  };
}

module.exports = { buildQuestionPayload };
