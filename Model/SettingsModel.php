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
    /** The cached ExposureCheck answer (JSON: key, state, checked_at). */
    public const EXPOSURE = 'exposure';
    private const NAMES = [self::RETENTION_LOCAL, self::SCHEDULE, self::EXPOSURE];
    private const POSITIVE_INT = '/^[1-9][0-9]{0,5}$/D';

    public function get(string $name, string $default): string
    {
        $value = $this->db->table(self::TABLE)->eq('name', $name)->findOneColumn('value');

        return $value === null || $value === false ? $default : (string) $value;
    }

    /** retention_local as a positive int; anything stored that is not one gives the default. */
    public function retentionLocal(): int
    {
        $value = $this->get(self::RETENTION_LOCAL, self::RETENTION_DEFAULT);

        return preg_match(self::POSITIVE_INT, $value) ? (int) $value : (int) self::RETENTION_DEFAULT;
    }

    public function set(string $name, string $value): void
    {
        if (!in_array($name, self::NAMES, true)) {
            throw new \InvalidArgumentException('Unknown Lifeboat setting');
        }
        if ($name === self::RETENTION_LOCAL && !preg_match(self::POSITIVE_INT, $value)) {
            throw new \InvalidArgumentException('retention_local is a positive whole number');
        }
        $table = $this->db->table(self::TABLE);
        if ($table->eq('name', $name)->exists()) {
            $this->db->table(self::TABLE)->eq('name', $name)->update(['value' => $value]);
        } else {
            $this->db->table(self::TABLE)->insert(['name' => $name, 'value' => $value]);
        }
    }
}
