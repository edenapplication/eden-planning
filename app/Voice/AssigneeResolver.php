<?php

namespace App\Voice;

use App\Models\User;
use App\Services\HierarchyService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class AssigneeResolver
{
    public function __construct(private HierarchyService $hierarchy)
    {
    }

    /**
     * Collaborateur à qui confier la tâche (parmi les personnes attribuables).
     *
     * @return array{status: string, user_id: ?int, candidates: array<int, array{id: int, name: string}>}
     * status : none | self | resolved | ambiguous | not_found
     */
    public function resolve(User $requester, ?string $spoken): array
    {
        return $this->resolveAmong($requester, $this->hierarchy->assignableUsers($requester)->get(), $spoken);
    }

    /**
     * Personnes avec qui partager une tâche confidentielle : tous les comptes actifs, supérieurs compris.
     *
     * @param  array<int, string>  $names
     * @return array{ids: array<int, int>, pending: array<int, array{spoken: string, status: string, candidates: array}>}
     */
    public function resolveMany(User $requester, array $names): array
    {
        $pool = User::active()->where('id', '!=', $requester->id)->get();
        $ids = [];
        $pending = [];

        foreach ($names as $name) {
            $result = $this->resolveAmong($requester, $pool, $name);

            if ($result['status'] === 'resolved') {
                $ids[] = $result['user_id'];
            } elseif (in_array($result['status'], ['ambiguous', 'not_found'], true)) {
                $pending[] = [
                    'spoken' => $name,
                    'status' => $result['status'],
                    'candidates' => $result['candidates'],
                ];
            }
        }

        return ['ids' => array_values(array_unique($ids)), 'pending' => $pending];
    }

    /** @param Collection<int, User> $users */
    private function resolveAmong(User $requester, Collection $users, ?string $spoken): array
    {
        $spoken = trim((string) $spoken);

        if ($spoken === '') {
            return ['status' => 'none', 'user_id' => null, 'candidates' => []];
        }

        $query = $this->normalize($spoken);

        if (in_array($query, config('voice.self_words'), true)) {
            return ['status' => 'self', 'user_id' => $requester->id, 'candidates' => []];
        }

        $scored = $users
            ->map(fn (User $u) => ['user' => $u, 'score' => $this->score($query, $u)])
            ->filter(fn (array $row) => $row['score'] >= 0.75)
            ->sortByDesc('score')
            ->values();

        if ($scored->isEmpty()) {
            return ['status' => 'not_found', 'user_id' => null, 'candidates' => []];
        }

        $candidates = $scored->take(5)->map(fn (array $row) => [
            'id' => $row['user']->id,
            'name' => $row['user']->full_name,
        ])->all();

        $top = $scored[0]['score'];
        $second = $scored[1]['score'] ?? 0.0;

        if ($top >= 0.9 && $top - $second >= 0.1) {
            return [
                'status' => $scored[0]['user']->id === $requester->id ? 'self' : 'resolved',
                'user_id' => $scored[0]['user']->id,
                'candidates' => $candidates,
            ];
        }

        return ['status' => 'ambiguous', 'user_id' => null, 'candidates' => $candidates];
    }

    private function score(string $query, User $user): float
    {
        $first = $this->normalize($user->first_name);
        $last = $this->normalize($user->last_name);

        $variants = array_filter([
            $first,
            $last,
            "{$first} {$last}",
            "{$last} {$first}",
            $this->normalize($user->login),
        ]);

        $best = 0.0;

        foreach ($variants as $variant) {
            $best = max($best, $this->similarity($query, $variant));
            $best = max($best, $this->similarity(str_replace(' ', '', $query), str_replace(' ', '', $variant)));
        }

        return $best;
    }

    private function similarity(string $a, string $b): float
    {
        if ($a === '' || $b === '') {
            return 0.0;
        }

        $max = max(strlen($a), strlen($b));

        return 1 - levenshtein($a, $b) / $max;
    }

    private function normalize(string $value): string
    {
        $value = Str::lower(Str::ascii($value));
        $value = preg_replace('/[^a-z0-9]+/', ' ', $value);

        return trim((string) $value);
    }
}