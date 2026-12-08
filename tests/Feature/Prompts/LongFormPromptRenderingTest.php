<?php

use App\Enums\Workflow;
use App\Exceptions\UnresolvedPromptPlaceholderException;
use App\Models\Component;
use App\Models\Topic;
use App\Services\Generation\LongFormPromptRenderer;
use App\Services\Generation\PromptRenderer;

function lfRenderer(): LongFormPromptRenderer
{
    return app(LongFormPromptRenderer::class);
}

/**
 * The single reason this renderer exists. The six new prompts instruct the
 * model to tag its own text with bracketed markers; the renderer the
 * recurring products use treats every bracketed uppercase word as a slot it
 * must fill, and throws when it cannot. All six prompts would fail before
 * reaching the model.
 */
it('leaves the markers the prompts tell the model to write', function (): void {
    $template = 'Mark anything you could not confirm as [UNVERIFIED], anything needing a check as '
        .'[VERIFY], and every invented figure as [SIMULATED]. Write about {{TOPIC}}.';

    expect(lfRenderer()->render($template, ['TOPIC' => 'Arctic shipping lanes']))
        ->toBe('Mark anything you could not confirm as [UNVERIFIED], anything needing a check as '
            .'[VERIFY], and every invented figure as [SIMULATED]. Write about Arctic shipping lanes.');
});

it('is the difference between these prompts rendering and failing', function (): void {
    $template = 'Tag unconfirmed claims [UNVERIFIED].';

    // The old renderer on the same text, for contrast.
    expect(fn () => app(PromptRenderer::class)->render($template, []))
        ->toThrow(UnresolvedPromptPlaceholderException::class);

    expect(lfRenderer()->render($template, []))->toBe($template);
});

it('still refuses to ship an unfilled slot', function (): void {
    // A document printing "{{BOOK_TOPIC}}" on its cover has gone to a
    // sovereign client with a template artefact on page one.
    expect(fn () => lfRenderer()->render('Write about {{BOOK_TOPIC}} for {{READER}}.', ['READER' => 'ministers']))
        ->toThrow(UnresolvedPromptPlaceholderException::class, 'BOOK_TOPIC');
});

it('substitutes in one pass, so a value is never rescanned', function (): void {
    // A topic whose own title quotes the prompt must not have the quoted
    // slot filled in turn.
    $rendered = lfRenderer()->render('Subject: {{TOPIC}}', ['TOPIC' => 'How {{DATE}} is chosen']);

    expect($rendered)->toBe('Subject: How {{DATE}} is chosen');
});

it('writes a date a model reads the way we mean it', function (): void {
    $this->travelTo('2026-12-01');

    $topic = Topic::factory()->for(Component::factory()->longForm(Workflow::Single))->create();

    // "12.01.26" is 12 January to a reader of most of the world, and these
    // documents are about getting dates right.
    expect(lfRenderer()->renderFor($topic, 'SGA.ES.001', now()))->toBeString();
    expect(lfRenderer()->variablesFor($topic, 'SGA.ES.001')['DATE'])->toBe('1 December 2026');
});

it('lets a topic override a component default but not a fixed value', function (): void {
    $component = Component::factory()->longForm()->create([
        'default_variables' => ['WORD_COUNT' => '4500', 'THESIS_ANGLE' => 'none given'],
        'fixed_variables' => ['TAGLINE' => 'A New Security Architecture for a Fractured World'],
    ]);

    $topic = Topic::factory()->for($component)->create([
        'variables' => ['WORD_COUNT' => '6000', 'TAGLINE' => 'Something the editor invented'],
    ]);

    $variables = lfRenderer()->variablesFor($topic, 'SGA.ES.001');

    expect($variables['WORD_COUNT'])->toBe('6000')
        ->and($variables['THESIS_ANGLE'])->toBe('none given')
        // A series constant is the component's to set, not a topic's.
        ->and($variables['TAGLINE'])->toBe('A New Security Architecture for a Fractured World');
});

it('will not let a topic choose its own document reference', function (): void {
    $topic = Topic::factory()->for(Component::factory()->longForm())->create([
        'variables' => ['DOCUMENT_REF' => 'SGA.MADE.UP'],
    ]);

    // The reference is allocated by the code sequence and printed on the
    // cover; a document whose cover disagrees with its record is unusable.
    expect(lfRenderer()->variablesFor($topic, 'SGA.ES.007')['DOCUMENT_REF'])->toBe('SGA.ES.007');
});

it('lists the slots a template uses', function (): void {
    $slots = lfRenderer()->slotsIn('{{BOOK_TOPIC}} for {{READER}}, tagged [UNVERIFIED], again {{READER}}.');

    expect($slots)->toBe(['BOOK_TOPIC', 'READER']);
});

it('ignores a single brace and a lowercase name', function (): void {
    $template = 'Use {braces} and {{lowercase}} literally.';

    expect(lfRenderer()->render($template, []))->toBe($template);
});

it('titles the product from the editor title, not the raw template', function (): void {
    // The first live run stored a product literally titled "{{TOPIC}}": the
    // bracket renderer leaves {{SLOT}} alone, so an unrendered template went
    // straight onto the product record.
    $component = Component::factory()->longForm(Workflow::Single)->create([
        'title_template' => '{{TOPIC}}',
    ]);
    $topic = Topic::factory()->for($component)->create([
        'title' => 'The Architecture of Monetary Coercion',
        'variables' => ['TOPIC' => 'The Architecture of Monetary Coercion'],
    ]);

    expect(lfRenderer()->renderTitle($topic))->toBe('The Architecture of Monetary Coercion');
});

it('falls back to the editor title rather than shipping a template', function (): void {
    $component = Component::factory()->longForm()->create(['title_template' => '{{NOBODY_FILLED_THIS}}']);
    $topic = Topic::factory()->for($component)->create(['title' => 'A filed topic']);

    expect(lfRenderer()->renderTitle($topic))->toBe('A filed topic');
});
