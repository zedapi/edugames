"use strict";

const FONT = 22;
const LINE = 28.6;
const HEIGHT = 446;
const GAP = 16;
const ALONE = { question: 1814, option: 799 };
const BESIDE_PICTURE = { question: 1173, option: 478 };
const OPTION_PADDING = 30;
const OPTION_MIN = 74;
const OPTION_GAP = 12;

const HUNDREDTHS = [
  [14, "\u202f"],
  [26, "'"],
  [28, "jĵіјilìíîïĩīĭįıĺļї"],
  [30, " .:I|\u00a0·ÌÍÎÏĨĪĬĮİІЇ‘’‚"],
  [32, "!,;¡;"],
  [36, "₏"],
  [38, "ªŧ•()[]ł‹›"],
  [40, "f²ºŀ"],
  [42, "\"{}°³1rtľŕŗřţț"],
  [46, "_гѓ"],
  [48, "*-ґ"],
  [50, "®ť₶∥․‧≀≬"],
  [52, "/\\szśŝşšźżžѕށ"],
  [56, "kvxķĸхчьэє7?¿ĳзт؝“”„⊦⊧"],
  [58, "2c«»çćĉċčвс∮∱∲∳"],
  [60, "+<=>JL^ou~¢¯±×òóôõö÷øùúûüĴĹĻĽĿŁōŏőŦũūŭůűųЃЈГТнопъҐ₻₼₾₿−≈≠≤≥ae§àáâãäåèéêëāăąēĕėęěаеклуяѐёќў₷"],
  [62, "3Fhn£¨¸ðñĥħńņňŋбийцѝ–₴ۼ"],
  [64, "4689EbdgpqÈÉÊËþďđĒĔĖĘĚĝğġģЀЁЕ5TZyýÿŢŤŷŹŻŽȚр⊺"],
  [66, "PÞßЎЗРУ"],
  [68, "дҝҟ"],
  [70, "#RYÝŔŖŘŶŸЧ₽℘0$BKSXĶŚŜŞŠЅЌБВКХЬҷҹ‥∖"],
  [72, "ЛЯ∦"],
  [74, "DGU¥¶ÐÙÚÛÜĎĐĜĞĠĢŨŪŬŮŰŲПм€&ACVÀÁÂÃÄÅÇĀĂĄĆĈĊČЄАСЭ‸℟"],
  [76, "HĤĦŉНЦы™←↑→↓"],
  [78, "NOQÑÒÓÔÕÖØŃŅŇŊŌŎŐОф…ЍДИЙЪ"],
  [82, "Ĳжю—ҜҶษ⊌⊻⊼⊽Զ"],
  [84, "шҡ∔∢∾∿⊰⊱⊹⊾⊿Ҹ"],
  [86, "ҩ⋀⋁"],
  [88, "wŵФmщҞ"],
  [90, "%"],
  [92, "æМMЫӸℜ℞∡⊨⊩⊪⊫⊭⊮⊯ػؼۺ"],
  [94, "©℗ℛ"],
  [96, "Æ"],
  [98, "œЖҨ∯"],
  [100, "@Ш⁲⁳ҵ"],
  [102, "WŴЩЮ℠Ҡҧ"],
  [106, "≪≫\u3099\u309a"],
  [110, "№"],
  [112, "Ҵ"],
  [114, "Œ"],
  [128, "Ҧ"],
  [132, "ඣ℡∰"],
  [138, "⊶⊷"],
  [142, "ൺ"],
  [150, "⅒\u0cf3"],
  [192, "ഐ"],
];
const FALLBACK_HUNDREDTHS = [
  [30, "·\u0485\u0486\u0610\u0611\u0612\u0613\u0614\u0616\u0617\u0618\u0619\u061a\u0656\u0658\u0659\u065b\u065c\u065d\u065e\u065f\u06d6\u06d7\u06d8\u06d9\u06da\u06db\u06dc\u06df\u06e0\u06e1\u06e2\u06e3\u06e7\u06e8\u06ea\u06eb\u06ec\u06ed\u093e\u093f\u0940\u0949\u094a\u094b\u094c\u094f\u0982\u0983\u09be\u09bf\u09c0\u09c7\u09c8\u09d7\u0a83\u0abe\u0abf\u0ac0\u0ac9\u0acb\u0acc\u0b02\u0b3e\u0b40\u0b57\u0bbf\u0bc1\u0d00\u0d01\u0d03\u0d3b\u0d3c\u0d3f\u0d40\u0d82\u0d83"],
  [40, "\u06e4\u0903\u093a\u093b\u0a03\u0a3e\u0a3f\u0a40\u0b03\u0b55\u0bc2\u0d41\u0d42\u0d81\u0dcf\u0dd0\u0dd1\u0dd8"],
  [50, "ʹ͵ͺͿ΄ΐΙΪίιϊӀӏՙ՚՛՜՝՞՟ՠլյչւֈ։֊׀׃׆וזיןנׯ׳،؛آأإاـ٫٬ٴۥۦހބޅކއވމފތގޑޒޔޕޖޙޚޛޢޤޥޱ\u094e\u09cb\u0afa\u0afb\u0afc\u0afd\u0afe\u0aff\u0b47\u0b48\u0bbe\u0bc7\u0d02\u0d43\u0d44\u0ddf\u0df3งเใๅຆຉຌຎຏຐຑຒຓຘຠຨຩຬ\u0ebaໞໟ་།ჼჽჾჿ፡ḷḹṛṝṭỈỉỊị"],
  [60, "ƒǎșɔɛͱͻͼͽΊέεζξςғҙҫҭӑӓӗӟӧӭӯӱӳӵӷӻէշջ־גךכױײ؍؟ءدذ٭ٱٲٳٵٶٷڈډڊڋڌڍڎڏڐہۂۃۄۅۉۊۏ۔ۮۯ۽۾ۿނރދލޏޓޗޘޜޠޡޣ\u09cc\u09fe\u0d3e\u0d47จฐยรวอฯะาำโไๆງເໂაბევიკმნპჟსქყშჩძწჭხჰჲჳჴჵჸჺ჻ṣẓấầẫắằẵẽếềễốồỗ"],
  [70, "ƐƙơǧȘəɣʋͰͷ΅ΓΕΞΣΤάΰαγδθλνοτυχϋόύџҍҒҕқҬүұҳӄӈӌӖәӛӞӡӣӥөӫӮӰӲӴӶӺӽӿՒբեզըիծկհձղճմնոռսվրցքօבדהחטלםסעףפץצרװؤةرزعغهو٠١٢٣٤٥٦٧٨٩٪ڑڒړڔڕږڗژڙڠۀۆۇۈۋە۰۱۲۳۴۵۶۷۸۹\u0b4c\u0bc6\u0dd9\u0df2กขคฅฉชฎฏดตถทธนบปผฝภมฤลฦศสหฮ฿แ๏๐๑๒๓๖ະາຳຽໃໄ໒გზუცჯჷჹḶḸṅṬạảẩậẳặẸẹẺẻẼẾỀỂểỄỆệọỏổộớờởỡợỲỳỵỷỸỹ"],
  [80, "ƆƑƔưƴǍǦɓɖɗΆΑΒΔΖΚΛΡΥΧΫήβηκμπρσφψђћҌҎҏҘҪҮҰҲһӃӐӒӠӢӤӦӬӹӼӾԲԵԸԻԼԿՀՁՃՅՇՈՉՋՍՏՐՑգդթժאמקת״ؠجحخؽؾؿمٸځڂڃڄڅچڇڿۍۑےۓ\u0b4b\u0d46\u0d57ฃฆซพฟฬ๔๕๗๘๙๚ກຂຄຈຊຍດຕຖນບປຢຣລວອຮໆ໐໑໔໕໗໘ტჱḍḥṄṇṚṜṢẒẠẢẤẦẨẪẬẮẰẲẴẶỐỒỖụủứừửữựỴỶ"],
  [90, "ƉƏƘƯƲƳͳͶΈΌΏΗΘΝΟΠΦΩωώЂЋЏҋҔҚңҥҺҽҿӂӆӇӊӋӘӚӝӨӪԱԳԷԺՊՓՔՕՖֆև֏ש؉قلنٯڧڨڵڶڷڸڹںڻڼڽ\u0bc8\u0bd7ฌญฑທຝພຟມສແ໓໖დთორფღჶḌḤṆẁẃẅỌỎỔỘỤỦỨỪỬỮỰ"],
  [100, "ƁƊƠΎΜΨљњҊҗҢӁӅӉӎӜԴԹԽԾՂՄՆՌՎախպտփ֍֎؆؇؈؋؎؏؞ئكڬڭڮھ۞۩ۻސޝޞޟ\u0bcbങฒณຜຯ໎໙።፣፤፥፦፧ṂỚỜỞỠỢ"],
  [110, "ͲΉҼҾӔӕبتثطظىيٮٹٺٻټٽپٿڀڟکګگڰڱڲڳڴیێېआऑऒओऔॐॴॵઅઊઍએઐૐૠஆஹഌയശഷ\u0d4b൩൵ൾඍඏඤ\u0ddaຫლṃẀẂẄ"],
  [120, "ЉЊҤӍ؊فڡڢڣڤڥڦਆஊ\u0bcaഓഫഹ൹ൽඌඖණ"],
  [130, "Җڪੴઆઑઓઔணഎഏഛഡബസ\u0d4aൡ൬൰\u0ddc\u0ddd\u0dde"],
  [140, "صضڝڞ௸അഘഞഢണ൲ඎඓ\u0ddb๛ໜໝ"],
  [150, "سشښڛڜഊഔ\u0d48\u0d4cൎඐ"],
  [160, "ஔ\u0bcc௵ആഝ"],
  [180, "ഈ"],
];
const WIDTHS = new Map(
  [...FALLBACK_HUNDREDTHS, ...HUNDREDTHS].flatMap(([width, chars]) => Array.from(chars, (char) => [char, (width * FONT) / 100])),
);
const EMS = [
  [0, /[\u200c-\u200f]|(?=\p{Mn})[\p{Script=Arabic}\p{Script=Bengali}\p{Script=Cyrillic}\p{Script=Devanagari}\p{Script=Gujarati}\p{Script=Gurmukhi}\p{Script=Hebrew}\p{Script=Inherited}\p{Script=Kannada}\p{Script=Khmer}\p{Script=Lao}\p{Script=Malayalam}\p{Script=Myanmar}\p{Script=Oriya}\p{Script=Sinhala}\p{Script=Tamil}\p{Script=Telugu}\p{Script=Thaana}\p{Script=Thai}\p{Script=Tibetan}]/u],
  [1.05, /[\u3000-\u3029\uff00-\uff60\p{Script=Bengali}\p{Script=Devanagari}\p{Script=Gujarati}\p{Script=Gurmukhi}\p{Script=Han}\p{Script=Hangul}\p{Script=Hiragana}\p{Script=Kannada}\p{Script=Katakana}\p{Script=Khmer}\p{Script=Malayalam}\p{Script=Myanmar}\p{Script=Oriya}\p{Script=Sinhala}\p{Script=Tamil}\p{Script=Telugu}\p{Script=Tibetan}\p{Script=Yi}]/u],
  [1.5, /[\p{Script=Arabic}\p{Script=Cyrillic}\p{Script=Ethiopic}\p{Script=Greek}\p{Script=Hebrew}]/u],
  [2.1, /[\p{Emoji_Presentation}\p{Script=Canadian_Aboriginal}\p{Script=Latin}]/u],
  [4, /./su],
];
const DOTTED_CIRCLE = 1.05;
const BREAKS_ANYWHERE = /[\p{Script=Han}\p{Script=Hangul}\p{Script=Hiragana}\p{Script=Katakana}]/u;
const BREAKS_INSIDE = /[^\p{L}\p{M}\p{N}]|[\p{Script=Khmer}\p{Script=Lao}\p{Script=Myanmar}\p{Script=Thai}]/u;

const UNREADABLE = /[\v\f\u0085\u2028\u2029\ufdfd]/;

function charWidth(char) {
  return WIDTHS.get(char) ?? EMS.find(([, chars]) => chars.test(char))[0] * FONT;
}

function widthsOf(word) {
  const chars = Array.from(word);

  return chars.map((char, index) => {
    const alone = char >= "\u0591" && /\p{M}/u.test(char) && !carries(chars[index - 1], char);

    return charWidth(char) + (alone ? DOTTED_CIRCLE * FONT : 0);
  });
}

function carries(letter, mark) {
  return /\p{L}/u.test(letter ?? "") && letter.codePointAt(0) >> 7 === mark.codePointAt(0) >> 7;
}

function unbreakable(word, most) {
  if (!BREAKS_INSIDE.test(word) && !BREAKS_ANYWHERE.test(word)) return 0;

  const runs = word.split(BREAKS_ANYWHERE).map((run) => widthsOf(run).reduce((sum, value) => sum + value, 0));
  const neighbours = runs.length > 1 ? 2 * charWidth("字") : 0;

  return Math.min(most, Math.max(...runs) + neighbours);
}

function countLines(text, lineWidth) {
  if (UNREADABLE.test(text)) return Infinity;

  const space = charWidth(" ");
  let lines = 1;
  let used = 0;

  for (const word of text.split(/[ \t\r\n]+/).filter(Boolean)) {
    const chars = widthsOf(word);
    const width = chars.reduce((sum, value) => sum + value, 0);

    if (used > 0 && used + space + width <= lineWidth) {
      used += space + width;
      continue;
    }

    if (used > 0) lines += 1;
    used = width;

    if (width > lineWidth) {
      const room = lineWidth - unbreakable(word, lineWidth / 2);
      if (/[^\p{L}\p{M}\p{N}]/u.test(word)) lines += 1;
      used = 0;
      for (const value of chars) {
        if (used + value > room) {
          lines += 1;
          used = 0;
        }
        used += value;
      }
    }
  }

  return lines;
}

function fitsBroadcast({ text, options, hasImage }) {
  const answers = (Array.isArray(options) ? options : [])
    .slice(0, 4)
    .map((option) => String(option ?? "").trim())
    .filter(Boolean);
  const width = hasImage ? BESIDE_PICTURE : ALONE;
  const heights = answers.map((option) =>
    Math.max(OPTION_MIN, countLines(option, width.option) * LINE + OPTION_PADDING),
  );
  let used = countLines(String(text ?? ""), width.question) * LINE + GAP;

  for (let row = 0; row < heights.length; row += 2) {
    used += Math.max(...heights.slice(row, row + 2)) + (row > 0 ? OPTION_GAP : 0);
  }

  return used <= HEIGHT;
}

module.exports = {
  fitsBroadcast,
  LIMITS: { FONT, LINE, HEIGHT, GAP, ALONE, BESIDE_PICTURE, OPTION_PADDING, OPTION_MIN, OPTION_GAP },
};
