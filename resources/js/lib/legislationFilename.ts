export type LegislationKindValue = 'ordinance' | 'resolution';

export type LegislationDateWarning = 'year_mismatch' | 'effectivity_before_enactment';

export function parseLegislationFilename(
    filename: string,
    kind: LegislationKindValue,
): { number: string | null; seriesYear: number | null } {
    const base = filename.replace(/^.*[/\\]/, '').replace(/\.[^.]+$/, '');
    const normalized = base
        .toLowerCase()
        .replace(/[._]+/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

    if (!normalized) {
        return { number: null, seriesYear: null };
    }

    const formatNumber = (year: number, seq: number): string => {
        const padded = String(seq).padStart(3, '0');

        return kind === 'ordinance' ? padded : `RES-${year}-${padded}`;
    };

    const patterns: Array<{ regex: RegExp; yearGroup: 1 | 2; seqGroup: 1 | 2 }> = [
        { regex: /\b(?:ord|res)[\s-]*([12]\d{3})[\s-]+(\d+)\b/, yearGroup: 1, seqGroup: 2 },
        { regex: /\b(?:no|number|#)?\s*(\d+)\s*(?:s|series)?\s*(?:of)?[\s-]*([12]\d{3})\b/, yearGroup: 2, seqGroup: 1 },
        { regex: /\b(\d{1,4})[\s-]+([12]\d{3})\b/, yearGroup: 2, seqGroup: 1 },
        { regex: /\b([12]\d{3})[\s-]+(\d{1,4})\b/, yearGroup: 1, seqGroup: 2 },
    ];

    for (const { regex, yearGroup, seqGroup } of patterns) {
        const match = regex.exec(normalized);

        if (!match) {
            continue;
        }

        const year = Number.parseInt(match[yearGroup] ?? '', 10);
        const seq = Number.parseInt(match[seqGroup] ?? '', 10);

        if (year >= 1900 && year <= 2100 && seq >= 1) {
            return {
                number: formatNumber(year, seq),
                seriesYear: year,
            };
        }
    }

    return { number: null, seriesYear: null };
}

export function extractYearFromDate(value: string | null | undefined): number | null {
    if (!value) {
        return null;
    }

    const match = /^(\d{4})-\d{2}-\d{2}$/.exec(value.trim());

    if (!match?.[1]) {
        return null;
    }

    const year = Number.parseInt(match[1], 10);

    return year >= 1900 && year <= 2100 ? year : null;
}

export function getLegislationDateWarnings({
    seriesYear,
    primaryDate,
    effectivityDate,
}: {
    seriesYear: number | string;
    primaryDate?: string | null;
    effectivityDate?: string | null;
}): LegislationDateWarning[] {
    const warnings: LegislationDateWarning[] = [];
    const parsedYear = typeof seriesYear === 'number' ? seriesYear : Number.parseInt(String(seriesYear), 10);
    const primaryYear = extractYearFromDate(primaryDate);

    if (primaryYear !== null && !Number.isNaN(parsedYear) && primaryYear !== parsedYear) {
        warnings.push('year_mismatch');
    }

    if (primaryDate && effectivityDate) {
        const primaryTime = Date.parse(primaryDate);
        const effectivityTime = Date.parse(effectivityDate);

        if (!Number.isNaN(primaryTime) && !Number.isNaN(effectivityTime) && effectivityTime < primaryTime) {
            warnings.push('effectivity_before_enactment');
        }
    }

    return warnings;
}
