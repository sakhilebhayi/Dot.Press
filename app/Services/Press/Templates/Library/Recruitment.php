<?php

namespace App\Services\Press\Templates\Library;

use App\Services\Press\Templates\Compose;
use App\Services\Press\Templates\Template;

/**
 * Presenting a role to candidates at a careers day, a school or college visit, or the first interview: who we are, the
 * job, a day in it, what we offer, how hiring works, and how to apply.
 */
final class Recruitment implements Template
{
    public static function meta(): array
    {
        return [
            'key' => 'recruitment',
            'name' => 'Recruitment presentation',
            'label' => 'We are hiring',
            'category' => 'business',
            'blurb' => 'Present a role to candidates at a careers day, a college visit or the start of an interview. Who we are, the job, a day in it, what we offer, how hiring works and how to apply.',
            'narrative' => 'Us, the role, the day, the offer, the process, apply: who we are, what you will do, what you bring, a day in the job, pay and growth, how we hire, how to apply',
            'theme' => 'slate',
            'tags' => ['recruitment', 'hiring', 'careers', 'job', 'vacancy', 'candidates', 'careers day'],
            'transition' => ['type' => 'push', 'dir' => 'l', 'dur' => 400, 'ease' => 'out'],
            'cover' => 'band',
            'icon' => 'user',
            'standard' => [
                'processes' => ['hiring-and-onboarding-an-employee', 'writing-a-job-description-and-advert'],
                'stages' => ['manage', 'grow'],
            ],
        ];
    }

    public static function compose(Compose $c): void
    {
        $c->beginSection('Who we are');
        $c->cover(
            'We are hiring a [job title]',
            '[Business name], [town or city]',
            'Replace with the closing date for applications',
            'Put the job title in the first slide, exactly as it appears in the advert. Candidates decide in seconds whether this is for them. Replace the title, business name and place.',
        );

        $c->points(
            'Who we are',
            [
                '**What we do.** [What the business does, in one sentence a school leaver would understand.]',
                '**Who we serve.** [The kind of customers we work for.]',
                '**How we work.** [One thing that makes working here different.]',
            ],
            'Describe the business plainly. Candidates check what you say against what they see, so only claim what is true. Replace the three lines with your own.',
            'Plain words, true claims.',
        );

        $c->beginSection('The role');
        $c->compare(
            'The job',
            ['What you will do', ['[Main task one]', '[Main task two]', '[Main task three]']],
            ['What you bring', ['[Qualification, only if the job needs it]', '[Experience, in years or kind]', '[A skill or quality]']],
            'Ask only for what the job really needs. Every requirement you add shuts out good people. Ask nothing about age, marital status, pregnancy, religion or anything else that has nothing to do with the work. Replace both columns with your own.',
            ['reveal' => 'right'],
        );

        $c->timeline(
            'A day in the job',
            [['[07:30]', 'Start at [place]: [first task].'], ['[10:00]', '[The main work of the day].'], ['[13:00]', '[Afternoon work or customer visits].'], ['[16:30]', 'Finish: [how the day ends].']],
            'Show a real day, including the hard parts, so the right people apply and the wrong ones do not. Ask someone in the job to check it. Replace the four times and tasks with your own.',
        );

        $c->imageSide(
            'left',
            'Where you will work',
            ['[Workshop, office, site or shop]', 'Team of [number], led by [name]', 'Hours: [days and times]'],
            'A photo of the place of work and the team, with their permission',
            'Show the real place of work, not a stock photo. Say the hours and where the work happens, so nobody is surprised on the first day. Replace the picture and the three lines.',
        );

        $c->beginSection('What we offer');
        $c->columns(
            'What we offer',
            ['**Pay.** [The salary or wage range.]', '**Benefits.** [Leave above the legal minimum, medical aid, pension, transport.]'],
            ['**Training.** [What you will learn in the first year.]', '**Growth.** [Where this job can lead.]'],
            'State the pay range. Candidates who know it apply with their eyes open, and you save interviews that end on money. List only benefits you really give. Replace both columns with your own.',
        );

        $c->data(
            'How we hire',
            Compose::table([
                ['Step', 'What happens', 'How long'],
                ['Apply', 'Send your CV and a short letter', 'By [closing date]'],
                ['Shortlist', 'We read every application', '[1 week]'],
                ['Interview', 'A conversation and a practical task', '[1 hour]'],
                ['Checks', 'References and, where the job needs it, qualifications', '[1 week]'],
                ['Offer', 'A written offer and a start date', '[2 days]'],
            ], [0.2, 0.55, 0.25], ['l', 'l', 'l']),
            ['Every applicant hears back, even if the answer is no.'],
            'Replace with your own steps and times.',
            'Tell candidates every step and how long it takes, and keep to it. Promise that everyone will hear back, and then make sure they do. Replace the steps, times and closing date with your own.',
        );

        $c->quote(
            '[A short line from someone who already works here about what the job is really like.]',
            '[Name], [their role], with us since [year]',
            'A real person in the job is more convincing than anything the owner says. Ask them, use their own words, and get their permission. Replace the quote and the name.',
        );

        $c->closing(
            'How to apply',
            'Send your CV and a short letter by [closing date].',
            'Replace with the email, phone or link to apply',
            'End with one clear way to apply and the closing date. Stay after the talk to answer questions, and write down the names of people who show interest. Replace the contact details.',
        );
    }
}
