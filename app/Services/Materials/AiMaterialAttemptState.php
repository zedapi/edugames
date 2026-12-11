<?php

namespace App\Services\Materials;

class AiMaterialAttemptState
{
    private ?string $attemptId = null;

    private bool $providerResponseReceived = false;

    private bool $providerResponseIncomplete = false;

    private bool $providerRequestDispatched = false;

    public function reset(): void
    {
        $this->attemptId = null;
        $this->providerResponseReceived = false;
        $this->providerResponseIncomplete = false;
        $this->providerRequestDispatched = false;
    }

    public function setAttemptId(?string $attemptId): void
    {
        $this->attemptId = $attemptId;
    }

    public function attemptId(): ?string
    {
        return $this->attemptId;
    }

    public function markProviderResponseReceived(): void
    {
        $this->providerResponseReceived = true;
    }

    public function markProviderRequestDispatched(): void
    {
        $this->providerRequestDispatched = true;
    }

    public function providerRequestDispatched(): bool
    {
        return $this->providerRequestDispatched;
    }

    public function markProviderResponseIncomplete(): void
    {
        $this->providerResponseIncomplete = true;
    }

    public function providerResponseReceived(): bool
    {
        return $this->providerResponseReceived;
    }

    public function providerResponseIncomplete(): bool
    {
        return $this->providerResponseIncomplete;
    }
}
