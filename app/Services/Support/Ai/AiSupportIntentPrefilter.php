<?php

namespace App\Services\Support\Ai;

class AiSupportIntentPrefilter
{
    private const HUMAN_ONLY_PATTERNS = [
        '/\b(refund|chargeback|money back|cancel (my )?(payment|subscription))\b/iu',
        '/\b(pul\w*\s+qaytar\w*|qaytarib\s+bering|to\'?lov\w*\s+qaytar\w*|qaytarish)\b/iu',
        '/(возврат\w*|верн\w*\s+(мне\s+)?деньг\w*|вернуть\s+оплат\w*|чарджбэк|отмен\w*\s+подписк\w*)/iu',
        '/\b(rückerstattung\w*|geld\s+zurück|erstattung\w*|rückbuchung\w*|abo\s+kündig\w*)\b/iu',
        '/\b(reembols\w*|devoluci[oó]n\w*|devuelv\w*\s+(mi\s+)?dinero|cancelar\s+(mi\s+)?suscripci[oó]n)\b/iu',
    ];

    private const DELETE_ACCOUNT_PATTERNS = [
        '/\b(delete|remove|o\'?chir\w*|удал\w*|löschen|entfernen|elimin\w*|borr\w*)\s+(my\s+|mening\s+|мой\s+|mein\w*\s+|mi\s+)?(account|akkaunt\w*|аккаунт\w*|konto|cuenta)\b/iu',
        '/\b(akkaunt\w*|hisob\w*|profil\w*|аккаунт\w*|konto|cuenta)\b[^.?!]{0,30}\b(o\'?chir\w*|удал\w*|löschen|entfernen|elimin\w*|borr\w*)/iu',
        '/\b(dar\s+de\s+baja|close\s+my\s+account|konto\s+schließen)\b/iu',
    ];

    private const CONTENT_OBJECT_PATTERNS = [
        '/\b(rasm\w*|surat\w*|foto\w*|avatar\w*|to\'?plam\w*|savol\w*|material\w*|o\'?yin\w*|sessiya\w*|qurilma\w*)\b/iu',
        '/(фото|картинк\w*|набор\w*|вопрос\w*|материал\w*|игр\w*|сесси\w*|устройств\w*)/iu',
        '/\b(photo|picture|avatar|set|question|material|game|session|device)s?\b/iu',
        '/\b(bild|foto|frage\w*|material\w*|spiel\w*|sitzung\w*|gerät\w*)\b/iu',
        '/\b(foto|imagen|pregunta\w*|material\w*|juego\w*|sesi[oó]n|dispositivo\w*)\b/iu',
    ];

    private const ACCESS_LOSS_PATTERNS = [
        '/\b(can\'?t|cannot|can not|unable to)\s+(log\s?in|sign\s?in|get\s+in(to)?|access)\b/iu',
        '/\b(locked out|lost access( to)?)\b/iu',
        '/\b(forgot|forgotten)\s+(my\s+)?(password|e-?mail|login)\b/iu',
        '/\b(akkaunt\w*|hisob\w*|profil\w*|parol\w*|login\w*|pochta\w*|email\w*)\b[^.?!]{0,40}\b(kir(a|ib)?\s*ol(a)?may\w*|kirolmay\w*|kirish\s+imkon\w*\s+yo\'?q|ishlamay\w*)/iu',
        '/\b(parol\w*|login\w*|akkaunt\w*|hisob\w*|pochta\w*|email\w*)\b[^.?!]{0,40}\b(unut(d|g)\w*|esimdan\s+chiq\w*|esdan\s+chiq\w*|yo\'?qol\w*)/iu',
        '/(не\s+мог\w*\s+(войти|зайти|получить\s+доступ)|не\s+пускает|забы\w*\s+(пароль|почт\w*|логин)|не\s+помню\s+(пароль|почт\w*)|потеря\w*\s+доступ)/iu',
        '/\b(kann|konnte)\w*\s+(mich\s+)?nicht\s+(an|ein)melden\b/iu',
        '/\b(passwort|zugang|zugriff)\w*\s+(vergessen|verloren)\b/iu',
        '/\b(no\s+puedo\s+(entrar|iniciar\s+sesi[oó]n|acceder)|no\s+tengo\s+acceso|he\s+perdido\s+(el\s+)?acceso|olvid[eé]\s+(mi\s+)?(contrase[nñ]a|correo))\b/iu',
    ];

    private const CHANGE_REQUEST_PATTERNS = [
        '/(o\'?zgartir\w*|almashtir\w*|tikla\w*|yangila\w*)\s+(ber\w+|qilib\s+ber\w+)/iu',
        '/\b(iltimos)\b[^.?!]{0,40}(o\'?zgartir\w*|almashtir\w*|tikla\w*|yangila\w*)/iu',
        '/\b(please|pls|kindly)\b[^.?!]{0,40}\b(change|reset|update)\b/iu',
        '/\b(change|reset|update)\b[^.?!]{0,40}\b(for me|please)\b/iu',
        '/\b(can|could|would|will)\s+you\b[^.?!]{0,40}\b(change|reset|update)\b/iu',
        '/\b(смените|поменяйте|измените|сбросьте|сделайте)\b/iu',
        '/\bпожалуйста\b[^.?!]{0,40}(смен\w*|помен\w*|измен\w*|сброс\w*)/iu',
        '/\b(ändern|setzen|wechseln)\s+sie\b/iu',
        '/\bbitte\b[^.?!]{0,40}(ändern|zurücksetzen|wechseln)/iu',
        '/(ändern|zurücksetzen|wechseln)[^.?!]{0,20}\bbitte\b/iu',
        '/\b(cambie|cambia|restablece|restablezca|actualice)\b[^.?!]{0,30}\b(mi|mis)\b/iu',
        '/\bpor\s+favor\b[^.?!]{0,40}(cambi\w*|restablec\w*|actualic\w*)/iu',
    ];

    private const SELF_SERVICE_PATTERNS = [
        '/\b(change|update|reset)\b[^.?!]{0,20}\b(e-?mail|password|login)\b/iu',
        '/\b(email|pochta|parol|login)\w*\b[^.?!]{0,20}\b(o\'?zgartir\w*|almashtir\w*|tikla\w*|yangila\w*)/iu',
        '/(смен\w*|измен\w*|сброс\w*|поменя\w*)[^.?!]{0,20}(почт\w*|e-?mail|парол\w*|логин\w*)/iu',
        '/(почт\w*|парол\w*|логин\w*)[^.?!]{0,20}(смен\w*|измен\w*|сброс\w*|поменя\w*)/iu',
        '/\b(e-?mail|passwort|login)\b[^.?!]{0,20}\b(ändern|zurücksetzen|wechseln)\b/iu',
        '/\b(cambiar|restablecer|actualizar)\b[^.?!]{0,20}\b(correo|contrase[nñ]a|email)\b/iu',
    ];

    /**
     * A how-or-where word next to the change itself, in either word order; a how
     * word elsewhere in the text does not release a change request.
     */
    private const SELF_SERVICE_QUESTION_PATTERNS = [
        '/\b(how|where|which)\b[^.?!]{0,40}\b(change|update|reset)\b[^.?!]{0,20}\b(e-?mail|password|login)\b/iu',
        '/\b(parol\w*|pochta\w*|email\w*|login\w*)\b[^.?!]{0,30}\b(qanday|qanaqa|qayer\w*|qaysi)\b[^.?!]{0,30}(o\'?zgartir\w*|almashtir\w*|tikla\w*|yangila\w*)/iu',
        '/\b(qanday|qanaqa|qayer\w*|qaysi)\b[^.?!]{0,40}\b(parol\w*|pochta\w*|email\w*|login\w*)\b[^.?!]{0,30}(o\'?zgartir\w*|almashtir\w*|tikla\w*|yangila\w*)/iu',
        '/\b(как|где|откуда|каким\s+образом)\b[^.?!]{0,40}(смен\w*|измен\w*|сброс\w*|поменя\w*)[^.?!]{0,20}(почт\w*|парол\w*|логин\w*|e-?mail)/iu',
        '/\b(как|где|откуда)\b[^.?!]{0,40}(почт\w*|парол\w*|логин\w*)[^.?!]{0,20}(смен\w*|измен\w*|сброс\w*|поменя\w*)/iu',
        '/\b(wie|wo|woher)\b[^.?!]{0,50}\b(e-?mail|passwort|login)\b[^.?!]{0,30}(ändern|zurücksetzen|wechseln)/iu',
        '/\b(wie|wo|woher)\b[^.?!]{0,50}(ändern|zurücksetzen|wechseln)[^.?!]{0,20}\b(e-?mail|passwort|login)\b/iu',
        '/\b(c[oó]mo|d[oó]nde|cu[aá]l)\b[^.?!]{0,50}(cambi\w*|restablec\w*|actualiz\w*)[^.?!]{0,30}(correo|contrase[nñ]a|email)/iu',
    ];

    /**
     * Only ever narrows: a match routes the text to staff, a miss decides nothing.
     * A change the user makes on their own pages is left to the assistant when the
     * text asks how or where to make it; a request to make it for them, a deletion
     * of the account itself and any loss of access still go to staff.
     */
    public function requiresHuman(string $text): bool
    {
        if ($this->matches(self::HUMAN_ONLY_PATTERNS, $text, true)
            || $this->matches(self::ACCESS_LOSS_PATTERNS, $text, true)
            || $this->matches(self::CHANGE_REQUEST_PATTERNS, $text, true)) {
            return true;
        }

        if ($this->matches(self::DELETE_ACCOUNT_PATTERNS, $text, true)
            && ! $this->matches(self::CONTENT_OBJECT_PATTERNS, $text, false)) {
            return true;
        }

        if (! $this->matches(self::SELF_SERVICE_PATTERNS, $text, true)) {
            return false;
        }

        return ! $this->matches(self::SELF_SERVICE_QUESTION_PATTERNS, $text, false);
    }

    /**
     * @param  list<string>  $patterns
     */
    private function matches(array $patterns, string $text, bool $onError): bool
    {
        foreach ($patterns as $pattern) {
            $match = preg_match($pattern, $text);

            if ($match === false) {
                if ($onError) {
                    return true;
                }

                continue;
            }

            if ($match === 1) {
                return true;
            }
        }

        return false;
    }
}
