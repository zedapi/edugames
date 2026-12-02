<?php

namespace App\Enums;

enum OrganizationRole: string
{
    case Owner = 'owner';
    case Admin = 'admin';
    case Teacher = 'teacher';

    public static function normalize(self|string|null $role): self
    {
        if ($role instanceof self) {
            return $role;
        }

        return match (strtolower(trim((string) $role))) {
            'owner' => self::Owner,
            'admin' => self::Admin,
            default => self::Teacher,
        };
    }

    public function managesOrganization(): bool
    {
        return in_array($this, [self::Owner, self::Admin], true);
    }

    /**
     * @return array<int, string>
     */
    public static function managerValues(): array
    {
        return [self::Owner->value, self::Admin->value];
    }

    public function labelKey(): string
    {
        return 'organization.roles.'.$this->value;
    }
}
