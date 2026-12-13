<?php

namespace App\Services\Press\Templates\Library;

use App\Services\Press\Templates\Compose;
use App\Services\Press\Templates\Template;

/**
 * Telling the team about a change that touches their work: a new manager or supervisor, a new department, a new way
 * of working. News first, then what it means for each person, then what happens next and who to ask.
 */
final class CompanyAnnouncement implements Template
{
    public static function meta(): array
    {
        return [
            'key' => 'company-announcement',
            'name' => 'Company announcement',
            'label' => 'Announcement',
            'category' => 'business',
            'blurb' => 'Tell the team about a change that touches their work, such as a new manager, a new department or a new way of working. The news, why, what it means for each person, and what happens next.',
            'narrative' => 'News, reason, impact, next steps: what is changing, why now, what it means for you, who to go to, the handover, what stays the same',
            'theme' => 'boardroom',
            'tags' => ['announcement', 'team', 'change', 'appointment', 'new manager', 'restructure'],
            'transition' => ['type' => 'fade', 'dir' => 'l', 'dur' => 400, 'ease' => 'out'],
            'cover' => 'band',
            'icon' => 'users',
            'standard' => [
                'processes' => ['appointing-a-manager-or-supervisor', 'setting-up-departments-as-the-business-grows'],
                'stages' => ['grow'],
            ],
        ];
    }

    public static function compose(Compose $c): void
    {
        $c->beginSection('The news');
        $c->cover(
            '[Name] is our new [role]',
            'What is changing, why, and what it means for you',
            'Replace with the date and the name of the person announcing',
            'Say the news in the first sentence, before anything else. People listen to the rest only once they know what the change is. Replace the title with the change itself: a name and a role, or the new department.',
        );

        $c->points(
            'What is changing',
            [
                '**What.** The change in one sentence a new employee would understand.',
                '**From when.** The date it starts.',
                '**Who it affects.** The teams or roles whose work changes.',
            ],
            'Keep this slide factual. Say what changes, from which date, and for whom. If something is not decided yet, say so and say when it will be.',
            'Three facts, nothing more.',
        );

        $c->points(
            'Why we are doing this',
            [
                '**The reason.** What the business needs that it does not have today.',
                '**What we expect.** The improvement people will notice.',
                '**How we decided.** Who was consulted and what was considered.',
            ],
            'People accept a change more readily when they understand the reason. Give the real one, in plain words. If employees were consulted, say so; if they were not, do not claim they were.',
            'The real reason, in plain words.',
        );

        $c->beginSection('What it means for you');
        $c->compare(
            'Before and after',
            ['Until now', ['Questions about leave went to the owner', 'Orders were approved by whoever was in', 'Each shift planned its own week']],
            ['From [date]', ['Questions about leave go to [name]', 'Orders are approved by [name]', 'One weekly plan for all shifts']],
            'Show the everyday difference, not the organisation chart. Use examples people will meet in their first week. Replace both columns with your own.',
            ['reveal' => 'right'],
        );

        $c->imageSide(
            'right',
            'Meet [name]',
            ['[Years] with us, most recently as [role]', 'Will look after [team or area]', 'Best way to reach them: [phone or email]'],
            'A clear photo of the person, at work if you have one',
            'Introduce the person, not the job description. Three lines: their background, what they will look after, and how to reach them. If this is a new department rather than a person, show the team instead. Replace the picture with a real photograph, with their permission.',
        );

        $c->data(
            'Who to go to for what',
            Compose::table([
                ['Your question', 'Ask', 'How to reach them'],
                ['Day to day work', '[Name]', '[Phone or email]'],
                ['Leave and time off', '[Name]', '[Phone or email]'],
                ['Pay and contracts', '[Name]', '[Phone or email]'],
                ['Anything else', '[Name]', '[Phone or email]'],
            ], [0.4, 0.25, 0.35], ['l', 'l', 'l']),
            ['One name for each kind of question.', 'Nobody has to guess who decides.'],
            'Replace every name with the real person.',
            'This is the slide people photograph. Put a name against each kind of question, so nobody has to guess. Replace the names and add or remove rows to match your business.',
        );

        $c->beginSection('What happens next');
        $c->timeline(
            'The handover',
            [['This week', 'Announcement and questions.'], ['Next two weeks', '[Name] works alongside the current person.'], ['From [date]', '[Name] takes over fully.'], ['After three months', 'We check how it is working and adjust.']],
            'Hand over in stages so nothing falls between two people. Give every step a date. Replace the four steps with your own plan.',
        );

        $c->points(
            'What stays the same',
            [
                '**Your job and your pay.** Unless you have been told otherwise, in person.',
                '**How we treat customers.** The standards do not change.',
                '**Who you work with every day.** Your team stays your team.',
            ],
            'Change makes people worry about what they might lose. Say clearly what is not changing. Only list what is true, and if a role does change, tell that person privately before this meeting.',
            'Say what is not changing.',
        );

        $c->closing(
            'Questions',
            'Ask now, or speak to [name] this week.',
            'Replace with the name, phone and email of the person to ask',
            'Leave real time for questions, and write down any you cannot answer yet. Promise a date for the answers and keep it. Thank the person taking on the new role, by name.',
        );
    }
}
