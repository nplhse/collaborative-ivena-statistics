<?php

declare(strict_types=1);

namespace App\Statistics\ClosureAnalytics\Application\Profile;

use Symfony\Contracts\Translation\TranslatorInterface;

/** Names a group profile by its specialities, departments, care levels and reasons. */
final readonly class ClosureProfileLabels
{
    public function __construct(
        private ClosureProfilePackedMembersParser $packedMembersParser,
        private TranslatorInterface $translator,
    ) {
    }

    public function labelFromPacked(string $packed): string
    {
        $rows = [];
        foreach ($this->packedMembersParser->parse($packed) as $member) {
            $rows[] = [$member->specialityName, $member->departmentName, $member->careLevel, $member->reason];
        }

        return $this->summarizeMembers($rows);
    }

    /**
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $members
     */
    public function summarizeMembers(array $members): string
    {
        if ([] === $members) {
            return '';
        }

        $specialities = [];
        $departments = [];
        $careLevels = [];
        $reasons = [];
        foreach ($members as [$speciality, $department, $careLevel, $reason]) {
            $specialities[$speciality] = $speciality;
            $departments[$department] = $department;
            $careLevels[$careLevel] = $this->catalogLabel('stats.closure.care_level.', $careLevel);
            $reasons[$reason] = $this->catalogLabel('stats.closure.reason.', $reason);
        }

        $detail = [$this->departmentSummary(array_values($departments))];
        if (1 === \count($careLevels)) {
            $detail[] = array_first($careLevels);
        }
        if (1 === \count($reasons)) {
            $detail[] = array_first($reasons);
        }

        return implode(', ', array_values($specialities))."\n".implode(' · ', array_filter(
            $detail,
            static fn (string $part): bool => '' !== $part,
        ));
    }

    /**
     * @param list<string> $names
     */
    private function departmentSummary(array $names): string
    {
        if (\count($names) <= 2) {
            return implode(', ', $names);
        }

        return $this->translator->trans('stats.closure.profile.department_summary', [
            'first' => $names[0],
            'second' => $names[1],
            'more' => \count($names) - 2,
        ], 'statistics');
    }

    private function catalogLabel(string $prefix, string $code): string
    {
        $key = $prefix.$code;
        $label = $this->translator->trans($key, [], 'statistics');

        return $label === $key ? $code : $label;
    }
}
