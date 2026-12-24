<?php

namespace App\Services\Home;

class HomeCardContexts
{
    public function __construct(private readonly HomeCardExperiment $experiment) {}

    public function issue(HomeCardContext $context, string $bindingHash): string
    {
        $json = json_encode([
            'experiment' => $this->experiment->id(),
            'group' => $context->variant,
            'day' => $context->day,
            'language' => $context->locale,
            'render' => $context->render,
            'slots' => $context->cards,
            'pools' => $context->substitutions,
        ], JSON_THROW_ON_ERROR);

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=').'.'.$this->experiment->contextSignature($json, $bindingHash);
    }

    public function read(?string $signed, string $bindingHash): ?HomeCardContext
    {
        [$encoded, $signature] = array_pad(explode('.', (string) $signed, 2), 2, '');
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);

        if ($json === false || $json === '' || ! hash_equals($this->experiment->contextSignature($json, $bindingHash), $signature)) {
            return null;
        }

        $fields = json_decode($json, true);

        if (! is_array($fields) || ($fields['experiment'] ?? null) !== $this->experiment->id()) {
            return null;
        }

        return new HomeCardContext(
            (string) $fields['group'],
            (string) $fields['day'],
            (string) $fields['language'],
            (string) $fields['render'],
            (array) $fields['slots'],
            (array) $fields['pools'],
        );
    }
}
