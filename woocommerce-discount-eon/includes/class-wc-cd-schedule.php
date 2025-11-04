<?php

namespace EON\DISCOUNTS;

/**
 * Control de ventanas de vigencia para los grupos de descuento.
 * - Zona horaria fija: America/Argentina/Buenos_Aires
 * - Los valores start_at / end_at se almacenan/leen como strings "datetime-local" (YYYY-MM-DDTHH:MM o YYYY-MM-DDTHH:MM:SS)
 */
class WC_CD_Schedule
{
    /** @var string Zona horaria fija para todo el plugin */
    const TZ = 'America/Argentina/Buenos_Aires';

    /**
     * Retorna timestamp (int) del "ahora" en la TZ fija.
     */
    public static function get_now_ts(): int
    {
        $tz = new \DateTimeZone(self::TZ);
        $now = new \DateTime('now', $tz);
        return $now->getTimestamp();
    }

    /**
     * Normaliza un valor "datetime-local" a \DateTime en TZ AR, o null si vacío/invalid.
     * Acepta "YYYY-MM-DDTHH:MM" y "YYYY-MM-DDTHH:MM:SS".
     */
    public static function parse_datetime_local(?string $value): ?\DateTime
    {
        if (!$value) return null;
        $value = trim($value);

        // Asegurar segundos si vienen sin ":SS"
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value)) {
            $value .= ':00';
        }

        $tz = new \DateTimeZone(self::TZ);
        try {
            return new \DateTime($value, $tz);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Devuelve true si el grupo está activo "ahora" (o en $now_ts) según start_at/end_at (en TZ AR).
     * Regla: activo si (no hay start o now>=start) y (no hay end o now<end)
     */
    public static function is_group_active(array $group, ?int $now_ts = null): bool
    {
        $tz = new \DateTimeZone(self::TZ);
        $now_ts = $now_ts ?? (new \DateTime('now', $tz))->getTimestamp();

        $start = isset($group['start_at']) ? self::parse_datetime_local($group['start_at']) : null;
        $end   = isset($group['end_at'])   ? self::parse_datetime_local($group['end_at'])   : null;

        $ok_start = !$start || ($now_ts >= $start->getTimestamp());
        $ok_end   = !$end   || ($now_ts <  $end->getTimestamp());

        return $ok_start && $ok_end;
    }

    /**
     * Convierte un valor guardado (con o sin segundos) a formato para atributo value de input type=datetime-local
     * Devuelve "YYYY-MM-DDTHH:MM" o '' si no hay valor.
     */
    public static function to_datetime_local_value($raw): string
    {
        if (!$raw || !is_string($raw)) return '';
        $dt = self::parse_datetime_local($raw);
        if (!$dt) return '';
        // Para el input datetime-local, conviene sin segundos
        return $dt->format('Y-m-d\TH:i');
    }
}
