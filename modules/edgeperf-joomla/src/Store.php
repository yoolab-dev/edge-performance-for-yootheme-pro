<?php

declare(strict_types=1);

namespace EdgePerf\Joomla;

use Joomla\Database\DatabaseInterface;
use Joomla\Database\Exception\ExecutionFailureException;
use Joomla\Database\ParameterType;

/** Named values in #__edgeperf_store: the learned profile, the write budget, timestamps. */
final class Store
{
    public const TABLE = '#__edgeperf_store';

    public function __construct(private readonly DatabaseInterface $db) {}

    public function get(string $name): ?string
    {
        $query = $this->db->getQuery(true)
            ->select($this->db->quoteName('value'))
            ->from($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('name') . ' = :name')
            ->bind(':name', $name);
        $value = $this->db->setQuery($query)->loadResult();

        return is_string($value) ? $value : null;
    }

    public function put(string $name, string $value): void
    {
        $now = time();
        if ($this->get($name) !== null) {
            $this->update($name, $value, $now);

            return;
        }
        $query = $this->db->getQuery(true)
            ->insert($this->db->quoteName(self::TABLE))
            ->columns($this->db->quoteName(['name', 'value', 'updated']))
            ->values(':name, :value, :updated')
            ->bind(':name', $name)
            ->bind(':value', $value)
            ->bind(':updated', $now, ParameterType::INTEGER);
        try {
            $this->db->setQuery($query)->execute();
        } catch (ExecutionFailureException) {
            $this->update($name, $value, $now); // inserted concurrently: last write wins
        }
    }

    public function delete(string $name): void
    {
        $query = $this->db->getQuery(true)
            ->delete($this->db->quoteName(self::TABLE))
            ->where($this->db->quoteName('name') . ' = :name')
            ->bind(':name', $name);
        $this->db->setQuery($query)->execute();
    }

    private function update(string $name, string $value, int $now): void
    {
        $query = $this->db->getQuery(true)
            ->update($this->db->quoteName(self::TABLE))
            ->set([$this->db->quoteName('value') . ' = :value', $this->db->quoteName('updated') . ' = :updated'])
            ->where($this->db->quoteName('name') . ' = :name')
            ->bind(':value', $value)
            ->bind(':updated', $now, ParameterType::INTEGER)
            ->bind(':name', $name);
        $this->db->setQuery($query)->execute();
    }
}
