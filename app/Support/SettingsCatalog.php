<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Validation\ValidationException;

/** Liste fermée des paramètres modifiables depuis l'administration, avec leurs bornes. */
final class SettingsCatalog
{
    /** @return array<int, array<string, mixed>> */
    public static function definitions(): array
    {
        return [
            ['key' => 'start_reminder_minutes', 'group' => 'Rappels', 'label' => 'Rappel avant le début d\'une tâche (minutes)', 'type' => 'int', 'min' => 1, 'max' => 240, 'default' => 10],
            ['key' => 'end_reminder_minutes', 'group' => 'Rappels', 'label' => 'Rappel avant la fin d\'une tâche en cours (minutes)', 'type' => 'int', 'min' => 1, 'max' => 240, 'default' => 10],
            ['key' => 'acceptance_urgent_minutes', 'group' => 'Rappels', 'label' => 'Acceptation urgente : délai avant le début (minutes)', 'type' => 'int', 'min' => 5, 'max' => 1440, 'default' => 60],
            ['key' => 'acceptance_reminder_hours', 'group' => 'Rappels', 'label' => 'Rappel d\'acceptation après (heures)', 'type' => 'int', 'min' => 1, 'max' => 168, 'default' => 24],
            ['key' => 'evaluation_reminder_hours', 'group' => 'Rappels', 'label' => 'Rappels d\'évaluation après (heures, séparées par des virgules)', 'type' => 'int_list', 'default' => [24, 48], 'help' => 'Exemple : 24, 48'],
            ['key' => 'evaluation_reminder_repeat_days', 'group' => 'Rappels', 'label' => 'Puis un rappel tous les (jours)', 'type' => 'int', 'min' => 1, 'max' => 30, 'default' => 3],
            ['key' => 'evaluation_reminder_max', 'group' => 'Rappels', 'label' => 'Nombre maximal de rappels d\'évaluation', 'type' => 'int', 'min' => 1, 'max' => 20, 'default' => 5],
            ['key' => 'evaluation_reminder_window', 'group' => 'Rappels', 'label' => 'Plage horaire des rappels d\'évaluation', 'type' => 'time_range', 'default' => ['08:00', '18:00']],

            ['key' => 'workload_threshold', 'group' => 'Planning', 'label' => 'Seuil de surcharge (1 = 100 % du temps disponible)', 'type' => 'float', 'min' => 0.5, 'max' => 2, 'default' => 1.0],
            ['key' => 'recurrence_horizon_days', 'group' => 'Planning', 'label' => 'Occurrences répétées générées à l\'avance (jours)', 'type' => 'int', 'min' => 14, 'max' => 180, 'default' => 60],
            ['key' => 'auto_start_enabled', 'group' => 'Planning', 'label' => 'Démarrage automatique des tâches à l\'heure prévue', 'type' => 'bool', 'default' => true],

            ['key' => 'evaluation_edit_hours', 'group' => 'Évaluation', 'label' => 'Délai pour modifier une évaluation (heures)', 'type' => 'int', 'min' => 1, 'max' => 168, 'default' => 24],

            ['key' => 'login_max_attempts', 'group' => 'Sécurité', 'label' => 'Échecs de connexion avant verrouillage', 'type' => 'int', 'min' => 3, 'max' => 10, 'default' => 5],
            ['key' => 'login_lockout_minutes', 'group' => 'Sécurité', 'label' => 'Durée du verrouillage (minutes)', 'type' => 'int', 'min' => 1, 'max' => 1440, 'default' => 15],

            ['key' => 'voice_max_seconds', 'group' => 'Voix', 'label' => 'Durée maximale d\'une dictée (secondes)', 'type' => 'int', 'min' => 10, 'max' => 180, 'default' => 60],
            ['key' => 'voice_daily_quota', 'group' => 'Voix', 'label' => 'Dictées par utilisateur et par jour', 'type' => 'int', 'min' => 1, 'max' => 500, 'default' => 30],
            ['key' => 'voice_languages', 'group' => 'Voix', 'label' => 'Langues de dictée', 'type' => 'langs', 'default' => ['fr', 'en']],

            ['key' => 'report_daily_quota', 'group' => 'Rapports', 'label' => 'Rédactions de rapport par IA, par personne et par jour', 'type' => 'int', 'min' => 1, 'max' => 200, 'default' => 20],
        ];
    }

    public static function find(string $key): ?array
    {
        foreach (self::definitions() as $definition) {
            if ($definition['key'] === $key) {
                return $definition;
            }
        }

        return null;
    }

    /** @return array<int, array{group: string, items: array<int, array<string, mixed>>}> */
    public static function current(): array
    {
        $groups = [];

        foreach (self::definitions() as $definition) {
            $definition['value'] = Setting::get($definition['key'], $definition['default']);
            $groups[$definition['group']][] = $definition;
        }

        return collect($groups)->map(fn ($items, $group) => ['group' => $group, 'items' => $items])->values()->all();
    }

    /** Valide et normalise une valeur ; lève une erreur de validation lisible sinon. */
    public static function normalize(array $definition, mixed $value): mixed
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([
            "values.{$definition['key']}" => "{$definition['label']} : {$message}",
        ]);

        switch ($definition['type']) {
            case 'int':
                if (! is_numeric($value) || (int) $value != $value) {
                    $fail('un nombre entier est attendu.');
                }
                $int = (int) $value;
                if ($int < $definition['min'] || $int > $definition['max']) {
                    $fail("la valeur doit être comprise entre {$definition['min']} et {$definition['max']}.");
                }

                return $int;

            case 'float':
                if (! is_numeric($value)) {
                    $fail('un nombre est attendu.');
                }
                $float = round((float) $value, 2);
                if ($float < $definition['min'] || $float > $definition['max']) {
                    $fail("la valeur doit être comprise entre {$definition['min']} et {$definition['max']}.");
                }

                return $float;

            case 'bool':
                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($bool === null) {
                    $fail('oui ou non attendu.');
                }

                return $bool;

            case 'int_list':
                if (! is_array($value) || $value === [] || count($value) > 6) {
                    $fail('indiquez entre 1 et 6 valeurs.');
                }
                $list = [];
                foreach ($value as $item) {
                    if (! is_numeric($item) || (int) $item != $item || (int) $item < 1 || (int) $item > 720) {
                        $fail('chaque valeur doit être un entier entre 1 et 720.');
                    }
                    $list[] = (int) $item;
                }
                $list = array_values(array_unique($list));
                sort($list);

                return $list;

            case 'time_range':
                $pattern = '/^([01]\d|2[0-3]):[0-5]\d$/';
                if (! is_array($value) || count($value) !== 2 || ! preg_match($pattern, (string) ($value[0] ?? '')) || ! preg_match($pattern, (string) ($value[1] ?? ''))) {
                    $fail('deux heures valides sont attendues.');
                }
                if ($value[0] >= $value[1]) {
                    $fail('la fin doit être après le début.');
                }

                return [$value[0], $value[1]];

            case 'langs':
                if (! is_array($value) || $value === [] || array_diff($value, ['fr', 'en']) !== []) {
                    $fail('choisissez au moins une langue (français, anglais).');
                }

                return array_values(array_unique($value));
        }

        $fail('type de paramètre inconnu.');
    }
}