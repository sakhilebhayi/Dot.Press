<?php

namespace App\Services\Press\Templates\Library;

use App\Services\Press\Templates\Compose;
use App\Services\Press\Templates\Template;

/**
 * One marketing campaign from plan to results: the goal, who it is for, the message and the offer, the channels and
 * budget, the dates, what happened against the targets, and what to keep or drop next time.
 */
final class MarketingCampaign implements Template
{
    public static function meta(): array
    {
        return [
            'key' => 'marketing-campaign',
            'name' => 'Marketing campaign',
            'label' => 'Campaign',
            'category' => 'sales',
            'blurb' => 'Plan one campaign and report on it afterwards in the same deck. The goal, who it is for, the message and offer, channels and budget, the dates, the results against targets and what to do next time.',
            'narrative' => 'Goal, audience, message, plan, results, lessons: what we want, who we are talking to, what we say, where and for how much, what happened, what we keep or drop',
            'theme' => 'launch',
            'tags' => ['campaign', 'marketing', 'promotion', 'advertising', 'results', 'budget', 'social media'],
            'transition' => ['type' => 'push', 'dir' => 'u', 'dur' => 400, 'ease' => 'out'],
            'cover' => 'rule',
            'icon' => 'bell',
            'standard' => [
                'processes' => ['planning-and-running-a-marketing-campaign'],
                'stages' => ['grow'],
            ],
        ];
    }

    public static function compose(Compose $c): void
    {
        $c->beginSection('The plan');
        $c->cover(
            '[Campaign name]',
            'The plan, and what happened',
            'Replace with the campaign dates and the presenter',
            'Use one deck for the whole campaign: present the plan before it starts, then add the results and present it again when it ends. Replace the name and dates.',
        );

        $c->points(
            'What we want',
            [
                '**The goal.** [One measurable result, such as 40 new customers.]',
                '**By when.** [The end date.]',
                '**Why now.** [The season, a new product or a quiet month to fill.]',
            ],
            'One goal you can count, with a date. "More awareness" cannot be checked; "40 new customers by 31 March" can. Replace the three lines with your own.',
            'One goal you can count.',
        );

        $c->imageSide(
            'right',
            'Who it is for',
            ['[Who: age, area, kind of business]', '[What they need or worry about]', '[Where they look: radio, WhatsApp, Facebook]'],
            'A photo of a real customer of this kind, with their permission',
            'Describe one kind of customer, not everyone. The narrower the audience, the easier every other choice in the campaign becomes. Replace the three lines and the picture.',
        );

        $c->compare(
            'The message and the offer',
            ['What we say', ['[The headline, in their words]', '[The one reason to choose us]', '[What to do next]']],
            ['What we offer', ['[The offer or price]', '[How long it lasts]', '[The conditions, said plainly]']],
            'Say one thing well. Put the conditions of any offer in plain view; hidden conditions lose customers and can break consumer law. Replace both columns with your own.',
        );

        $c->beginSection('Where and when');
        $c->data(
            'Channels and budget',
            Compose::table([
                ['Channel', 'What we will do', 'Budget', 'Target'],
                ['Social media', 'Three posts a week and one boosted post', 'R 3 000', '[200] enquiries'],
                ['Flyers', '2 000 flyers at [places]', 'R 2 500', '[60] enquiries'],
                ['Radio', 'Ten slots on [station]', 'R 8 000', '[100] enquiries'],
                ['Referrals', 'R 100 off for each friend brought', 'R 2 000', '[20] customers'],
            ], [0.18, 0.44, 0.16, 0.22], ['l', 'l', 'r', 'l'], null, 28),
            ['Every channel has its own target.', 'Ask each new customer where they heard of us.'],
            'Replace with your own channels, costs and targets.',
            'Give each channel a budget and a target, so you can tell afterwards which one worked. Plan how you will know: a code on the flyer, a question at the till, a separate number. Replace every row with your own.',
        );

        $c->timeline(
            'The dates',
            [['[Week 1]', 'Prepare: artwork, posts and flyers ready.'], ['[Week 2]', 'Launch on all channels.'], ['[Weeks 3 to 5]', 'Run it, and check the numbers every Monday.'], ['[Week 6]', 'Close, count the results and present them.']],
            'Fix the dates before you start, including the day you will count the results. Replace the four steps with your own.',
        );

        $c->beginSection('The results');
        $c->figures(
            'What happened',
            [['[46]', 'new customers, goal was 40'], ['R15.5k', 'spent, R15.5k planned'], ['R [337]', 'cost of each new customer']],
            'Did we reach the goal? Say it in one sentence. Replace every figure with your own.',
            'Lead with the goal and the answer: reached or not. Then what it cost, and the cost of each new customer, which is the number to compare with the next campaign. Replace every figure.',
        );

        $c->data(
            'Results by channel',
            Compose::chart('bar', ['Social media', 'Flyers', 'Radio', 'Referrals'], [
                ['name' => 'Target', 'values' => [200, 60, 100, 20]],
                ['name' => 'Actual', 'values' => [240, 25, 90, 31]],
            ], ['title' => 'Enquiries or customers by channel', 'sub' => 'Count']),
            ['Social media and referrals beat their targets.', 'Flyers brought in less than half.'],
            'Source: replace with your own count.',
            'Compare each channel with its own target. Be honest about the channel that did not work: that is the most useful line in the deck. Replace the channels and values with your own.',
        );

        $c->columns(
            'Next time',
            ['**Keep.** [What worked and why.]', '**Do more of.** [The channel that beat its target.]'],
            ['**Drop.** [What did not work.]', '**Try.** [One new thing to test.]'],
            'End with decisions, not a summary. Each line should change the next campaign. Replace both columns with your own.',
        );

        $c->closing(
            'Questions',
            'The next campaign starts on [date].',
            'Replace with the campaign lead\'s name, phone and email',
            'Close with the date of the next campaign or the decision you need from the room. Write down any questions you cannot answer and send the answers within a week.',
        );
    }
}
