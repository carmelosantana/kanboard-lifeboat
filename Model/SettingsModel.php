<?php
namespace Kanboard\Plugin\Lifeboat\Model;

use Kanboard\Core\Base;

/** Container key `lifeboatSettings`: lifeboat_settings, one row per known setting. */
class SettingsModel extends Base
{
    public const TABLE = 'lifeboat_settings';
    /** Local archives kept per pool by retention. */
    public const RETENTION_LOCAL = 'retention_local';
    public const RETENTION_DEFAULT = '5';
    public const SCHEDULE = 'schedule';
    private const NAMES = [self::RETENTION_LOCAL, self::SCHEDULE];

    public function get(string $name, string $default): string
    {
        $value = $this->db->table(self::TABLE)->eq('name', $name)->findOneColumn('value');

        return $value === null || $value === false ? $default : (string) $value;
    }

    public function set(string $name, string $value): void
    {
        if (!in_array($name, self::NAMES, true)) {
            throw new \InvalidArgumentException('Unknown Lifeboat setting');
        }
        $table = $this->db->table(self::TABLE);
        if ($table->eq('name', $name)->exists()) {
            $this->db->table(self::TABLE)->eq('name', $name)->update(['value' => $value]);
        } else {
            $this->db->table(self::TABLE)->insert(['name' => $name, 'value' => $value]);
        }
    }
}
