<?php

namespace App\Services\Press\Templates\Library;

use App\Services\Press\Templates\Compose;
use App\Services\Press\Templates\Template;

/**
 * Marking a milestone with the team, customers or partners: a year in business, a thousandth customer, a new branch.
 * What was reached, how, who made it happen, what it means, and what comes next, then thanks.
 */
final class Milestone implements Template
{
    public static function meta(): array
    {
        return [
            'key' => 'milestone',
            'name' => 'Milestone celebration',
            'label' => 'Milestone',
            'category' => 'business',
            'blurb' => 'Mark a milestone with your team, customers or partners, such as five years in business, a thousandth customer or a new branch. What you reached, how you got there, who made it happen and what comes next.',
            'narrative' => 'Reached, road, people, meaning, next: the milestone in numbers, how we got here, who made it happen, what it means, what comes next, thank you',
            'theme' => 'annual-report',
            'tags' => ['milestone', 'anniversary', 'celebration', 'achievement', 'thank you', 'team'],
            'transition' => ['type' => 'fade', 'dir' => 'l', 'dur' => 450, 'ease' => 'out'],
            'cover' => 'split',
            'icon' => 'trophy',
            'standard' => [
                'processes' => ['setting-yearly-goals-and-reviewing-them-monthly', 'running-the-yearly-strategy-review'],
                'stages' => ['grow'],
            ],
        ];
    }

    public static function compose(Compose $c): void
    {
        $c->beginSection('What we reached');
        $c->cover(
            '[Five years] of [business name]',
            'What we reached, how we got here, and what comes next',
            'Replace with the date and the name of the person speaking',
            'Name the milestone in the title, in the words you would use at a braai, not in a press statement. Replace the title with your own milestone: years in business, customers served, a new branch or a contract won.',
        );

        $c->figures(
            'The milestone in numbers',
            [['[5]', 'years in business'], ['[1200]', 'customers served'], ['[14]', 'people on the team']],
            'Three numbers that tell the story. Replace each one with your own.',
            'Pick the three numbers the people in the room will be proudest of. Use real figures from your records, and round them so they are easy to remember. Replace every number and label.',
        );

        $c->timeline(
            'How we got here',
            [['[Year one]', 'Started from [place] with [what we had].'], ['[Year two]', 'First big customer: [name or kind].'], ['[Year four]', 'Moved to [premises]; [number] people now.'], ['Today', 'We reached [the milestone].']],
            'Four moments, not the whole history. Include one hard moment and how the team got through it: people remember those. Replace the four steps with your own.',
        );

        $c->data(
            'Growth over the years',
            Compose::chart('bar', ['Year 1', 'Year 2', 'Year 3', 'Year 4', 'Year 5'], [
                ['name' => 'Customers', 'values' => [80, 190, 410, 760, 1200]],
            ], ['title' => 'Customers served each year', 'sub' => 'Count']),
            ['Each year we served more customers than the year before.', 'The biggest jump came after [what changed].'],
            'Source: replace with your own records.',
            'One chart, one measure. Customers, jobs completed, turnover or people employed all work. Replace the years and values with your own, and say in one sentence what caused the biggest jump.',
        );

        $c->beginSection('Who made it happen');
        $c->imageSide(
            'right',
            'The people behind it',
            ['[Name], who was here from day one', '[Team], who [what they did]', 'Every customer who came back'],
            'A photo of the team together, at work or at the last year end function',
            'Thank people by name, not as "the team". Ask permission before you show anyone in a photo. Replace the picture with your own and the three lines with the people who made the difference.',
        );

        $c->quote(
            '[A short line from a long standing customer or employee about what working with us has meant.]',
            '[Name], [customer since or role]',
            'Use a real quote, with permission, and keep it to two lines. Never write one yourself. Replace the quote and the name.',
        );

        $c->beginSection('What comes next');
        $c->points(
            'What this milestone means',
            [
                '**For our customers.** What they can count on from us.',
                '**For our team.** What it says about the work they do.',
                '**For the business.** What it makes possible next.',
            ],
            'Turn the celebration into meaning. Say what the milestone shows about the business, in plain words. Replace the three lines with your own.',
            'Why it matters, not only that it happened.',
        );

        $c->columns(
            'The next milestone',
            ['**Where we are going.** [The next goal, with a date.]', '**How we will know.** [The number we will track.]'],
            ['**What we need.** [People, equipment or customers.]', '**How you can help.** [One thing each person can do.]'],
            'End the business part with a clear next goal and a date, so the celebration points forward. Replace both columns with your own plan.',
        );

        $c->closing(
            'Thank you',
            'To everyone who helped us get here.',
            'Replace with the date and place of the celebration',
            'Close with thanks, said out loud and by name where you can. If there is a gathering, a gift or a bonus, say so here. Keep this short and warm.',
        );
    }
}
