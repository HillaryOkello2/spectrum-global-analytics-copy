<?php

namespace App\Enums;

/**
 * The steps a long-form document is written in.
 *
 * A stage is the unit of work that gets saved, and therefore the unit that
 * survives a crash. The client's test run was stopped twice by usage limits
 * and once by low memory, and no finished chapter was lost — that property is
 * the whole reason the pipeline is cut up this way rather than run as one
 * long call.
 */
enum StageKey: string
{
    /** Book only: the model reads the brief and reports what it needs. */
    case Intake = 'intake';

    /** Book only: chapter plan, scenarios, sources — checked by script. */
    case Blueprint = 'blueprint';

    /** Book only: one per chapter, each in its own fresh conversation. */
    case Chapter = 'chapter';

    /** Book only: front and back matter, written last. */
    case Matter = 'matter';

    /** Single-call products: the whole document. */
    case Draft = 'draft';

    /** Multi-part products: one of the three sections. */
    case Part = 'part';

    /** Every product: the audit, which researches and returns exact fixes. */
    case Audit = 'audit';

    /** A language pass after the audit. No number or citation may change. */
    case Polish = 'polish';

    /** Script only, no model: fixes applied, parts joined, checks run. */
    case Assemble = 'assemble';

    /**
     * Whether this stage calls the model at all.
     *
     * Assembly is a script. Charging it against the spend ceiling, or
     * retrying it as though a provider might be down, would both be wrong.
     */
    public function callsModel(): bool
    {
        return $this !== self::Assemble;
    }

    /**
     * Whether this stage's output is part of the document the reader gets.
     *
     * The audit report and the blueprint are working papers. They have leaked
     * into delivered text before — "Blueprint" and audit notes reached the
     * reader in the client's own test — so the assembler asks this rather
     * than assuming.
     */
    public function isReaderText(): bool
    {
        return in_array($this, [self::Chapter, self::Matter, self::Draft, self::Part, self::Polish], true);
    }
}
