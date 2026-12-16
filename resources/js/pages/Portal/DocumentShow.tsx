import { DocumentPdfViewer } from '@/components/documents/DocumentPdfViewer';
import { PortalContainer } from '@/components/portal/PortalContainer';
import { PortalDetailRow } from '@/components/portal/PortalDetailRow';
import { recordNumber, type PortalPublicationCard } from '@/components/portal/PortalRecordCard';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Notice } from '@/components/ui/notice';
import { Separator } from '@/components/ui/separator';
import { StatusChip, toneForState } from '@/components/ui/status';
import PortalLayout from '@/layouts/PortalLayout';
import { useFormatters } from '@/lib/format';
import { useTranslations } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import {
    ArrowLeft,
    ArrowUpRight,
    CalendarCheck2,
    CalendarDays,
    Check,
    Download,
    FileText,
    Hash,
    Info,
    Link2,
    Maximize2,
    Minimize2,
    Users,
} from 'lucide-react';
import { useMemo, useState } from 'react';

type Ordinance = {
    ordinance_number: string;
    series_year: number;
    enacted_on: string | null;
    effectivity_date: string | null;
    status?: string | null;
    has_signed_copy?: boolean;
    signed_copy_filename?: string | null;
};

type Resolution = {
    resolution_number: string;
    series_year: number;
    adopted_on: string | null;
    status?: string | null;
    has_signed_copy?: boolean;
    signed_copy_filename?: string | null;
};

type PublicationDetail = PortalPublicationCard & {
    abstract: string | null;
    session: string | null;
    tags: string[];
    redaction_applied: boolean;
    ordinance: Ordinance | null;
    resolution: Resolution | null;
};

type Seo = {
    title: string;
    description: string;
    type: string;
    url: string;
};

type Props = {
    publication: PublicationDetail;
    seo: Seo;
    variant?: 'ordinance' | 'resolution' | 'document';
    related?: PortalPublicationCard[];
};

type Passage = {
    heading: string | null;
    body: string;
};

/** "Section 3 — Mandatory Segregation at Source" opens a provision, not a paragraph. */
const PROVISION_HEADING = /^(section|sec\.|article|art\.|rule|chapter)\s+[\dIVXLC]+\b/i;

function splitIntoPassages(text: string | null): Passage[] {
    if (text === null || text.trim() === '') {
        return [];
    }

    return text
        .split(/\n\s*\n/)
        .map((block) => block.trim())
        .filter((block) => block !== '')
        .map((block) => {
            const [first = '', ...rest] = block.split('\n');
            const opener = first.trim();

            // A heading is a short line that titles the provision. A sentence that
            // merely opens with "Section 3 ..." keeps its punctuation and stays a
            // paragraph, so no record is silently restyled into headings.
            if (PROVISION_HEADING.test(opener) && opener.length <= 90 && !/[.;]$/.test(opener)) {
                return { heading: opener, body: rest.join('\n').trim() };
            }

            return { heading: null, body: block };
        });
}

export default function PortalDocumentShow({
    publication,
    seo,
    variant = 'document',
    related = [],
}: Props) {
    const { t } = useTranslations();
    const { formatDateLong } = useFormatters();
    const [expandedViewer, setExpandedViewer] = useState(false);
    const [copiedLink, setCopiedLink] = useState(false);

    const typeLabel =
        variant === 'ordinance'
            ? t('portal.document_type.ordinance')
            : variant === 'resolution'
              ? t('portal.document_type.resolution')
              : publication.document_type_label;

    const statusLabel =
        publication.status_label ??
        publication.ordinance?.status ??
        publication.resolution?.status ??
        null;
    const number = recordNumber(publication);
    const actionDate =
        publication.ordinance?.enacted_on ?? publication.resolution?.adopted_on ?? publication.published_at;
    const effectivityDate = publication.ordinance?.effectivity_date ?? null;
    const seriesYear = publication.ordinance?.series_year ?? publication.resolution?.series_year ?? null;
    const signedCopyAvailable = Boolean(
        publication.ordinance?.has_signed_copy || publication.resolution?.has_signed_copy,
    );
    const signedCopyFilename =
        publication.ordinance?.signed_copy_filename ?? publication.resolution?.signed_copy_filename ?? null;
    const signedCopyDownload = `/portal/documents/${publication.slug}/signed-copy/download`;
    const signedCopyPreview = `/portal/documents/${publication.slug}/signed-copy/preview`;
    const passages = useMemo(() => splitIntoPassages(publication.abstract), [publication.abstract]);
    const hasTextContent =
        passages.length > 0 ||
        Boolean(publication.summary) ||
        publication.tags.length > 0 ||
        publication.redaction_applied;

    async function copyLink() {
        try {
            await navigator.clipboard.writeText(window.location.href);
            setCopiedLink(true);
            window.setTimeout(() => setCopiedLink(false), 2000);
        } catch {
            // Clipboard access denied or unavailable.
        }
    }

    return (
        <PortalLayout title={seo.title} description={seo.description} ogType={seo.type} ogUrl={seo.url}>
            <section className="border-b border-line bg-surface-alt">
                <PortalContainer className="py-8 lg:py-10">
                    <Link
                        href="/portal/search"
                        className="inline-flex items-center gap-1.5 text-sm font-medium text-ink-muted transition-colors hover:text-ink"
                    >
                        <ArrowLeft aria-hidden="true" className="size-4" strokeWidth={1.75} />
                        {t('portal.back_to_search')}
                    </Link>

                    <div className="mt-5 flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between">
                        <div className="min-w-0 max-w-4xl">
                            <div className="flex flex-wrap items-center gap-2">
                                {typeLabel ? <Badge variant="secondary">{typeLabel}</Badge> : null}
                                {statusLabel ? (
                                    <StatusChip tone={toneForState(statusLabel)} className="capitalize">
                                        {statusLabel}
                                    </StatusChip>
                                ) : null}
                                {number ? (
                                    <span className="rounded-[var(--radius-xs)] border border-line bg-surface px-2 py-0.5 font-mono text-xs font-medium text-brand">
                                        {number}
                                    </span>
                                ) : null}
                            </div>

                            <h1 className="mt-3.5 text-2xl font-bold tracking-tight text-ink sm:text-3xl lg:text-4xl">
                                {publication.title}
                            </h1>

                            {publication.summary ? (
                                <p className="mt-3 max-w-3xl text-sm leading-relaxed text-ink-muted sm:text-base">
                                    {publication.summary}
                                </p>
                            ) : null}
                        </div>

                        <div data-print-hide className="flex shrink-0 flex-wrap items-center gap-2.5">
                            {signedCopyAvailable ? (
                                <Button variant="primary" asChild>
                                    <a href={signedCopyDownload}>
                                        <Download aria-hidden="true" strokeWidth={1.75} />
                                        {t('portal.download_pdf')}
                                    </a>
                                </Button>
                            ) : null}

                            <Button type="button" variant="secondary" onClick={() => void copyLink()}>
                                {copiedLink ? (
                                    <Check aria-hidden="true" className="text-success" strokeWidth={2} />
                                ) : (
                                    <Link2 aria-hidden="true" strokeWidth={1.75} />
                                )}
                                {copiedLink ? t('portal.link_copied') : t('portal.copy_link')}
                            </Button>
                        </div>
                    </div>
                </PortalContainer>
            </section>

            <PortalContainer className="grid flex-1 items-start gap-8 py-8 lg:grid-cols-[minmax(0,1fr)_21rem] lg:py-10">
                <div className="order-1 min-w-0 space-y-6">
                    {signedCopyAvailable ? (
                        <section
                            aria-label={t('portal.signed_copy_heading')}
                            className="overflow-hidden rounded-[var(--radius-lg)] border border-line bg-surface shadow-plate"
                        >
                            <div
                                data-print-hide
                                className="flex flex-wrap items-center justify-between gap-3 border-b border-line bg-surface-alt px-4 py-3 sm:px-5"
                            >
                                <div className="flex min-w-0 items-center gap-2.5">
                                    <FileText aria-hidden="true" className="size-4 shrink-0 text-brand" strokeWidth={1.75} />
                                    <h2 className="text-sm font-semibold text-ink">{t('portal.signed_copy_heading')}</h2>
                                    {signedCopyFilename ? (
                                        <span className="hidden truncate rounded-[var(--radius-xs)] border border-line bg-surface px-2 py-0.5 font-mono text-2xs text-ink-muted sm:inline-block sm:max-w-60">
                                            {signedCopyFilename}
                                        </span>
                                    ) : null}
                                </div>

                                <div className="flex items-center gap-2">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => setExpandedViewer((current) => !current)}
                                    >
                                        {expandedViewer ? (
                                            <Minimize2 aria-hidden="true" strokeWidth={1.75} />
                                        ) : (
                                            <Maximize2 aria-hidden="true" strokeWidth={1.75} />
                                        )}
                                        <span className="hidden sm:inline">
                                            {expandedViewer ? t('portal.collapse_viewer') : t('portal.expand_viewer')}
                                        </span>
                                    </Button>

                                    <Button variant="secondary" size="sm" asChild>
                                        <a href={signedCopyDownload} aria-label={t('portal.download_pdf')}>
                                            <Download aria-hidden="true" strokeWidth={1.75} />
                                            <span className="hidden sm:inline">{t('portal.download_pdf')}</span>
                                        </a>
                                    </Button>
                                </div>
                            </div>

                            <div
                                className={cn(
                                    'w-full bg-canvas-sunk/40 transition-[height] duration-200',
                                    expandedViewer ? 'h-[86vh] min-h-[680px]' : 'h-[72vh] min-h-[560px]',
                                )}
                            >
                                <DocumentPdfViewer src={signedCopyPreview} presentation className="h-full" />
                            </div>
                        </section>
                    ) : (
                        <Notice tone="info">{t('portal.no_signed_copy')}</Notice>
                    )}

                    {hasTextContent ? (
                        <article className="rounded-[var(--radius-lg)] border border-line bg-surface p-6 shadow-plate sm:p-8">
                            <p className="text-eyebrow text-ink-muted">{t('portal.document_overview')}</p>

                            {publication.redaction_applied ? (
                                <Notice tone="restricted" className="mt-4">
                                    {t('portal.redaction_notice')}
                                </Notice>
                            ) : null}

                            {passages.length > 0 ? (
                                <div className="record-prose mt-5 space-y-6">
                                    {passages.map((passage, index) => (
                                        <section key={`${passage.heading ?? 'passage'}-${index}`}>
                                            {passage.heading ? (
                                                <h2 className="text-md font-semibold text-ink">{passage.heading}</h2>
                                            ) : null}
                                            {passage.body ? (
                                                <p
                                                    className={
                                                        passage.heading
                                                            ? 'mt-2 whitespace-pre-line text-ink-muted'
                                                            : 'whitespace-pre-line text-ink-muted'
                                                    }
                                                >
                                                    {passage.body}
                                                </p>
                                            ) : null}
                                        </section>
                                    ))}
                                </div>
                            ) : publication.summary ? (
                                <p className="mt-4 leading-relaxed text-ink-muted">{publication.summary}</p>
                            ) : null}

                            {publication.tags.length > 0 ? (
                                <ul className="mt-6 flex flex-wrap gap-2">
                                    {publication.tags.map((tag) => (
                                        <li key={tag}>
                                            <Badge variant="outline">{tag}</Badge>
                                        </li>
                                    ))}
                                </ul>
                            ) : null}
                        </article>
                    ) : null}

                    <aside className="flex items-start gap-3 rounded-[var(--radius-lg)] border border-line bg-surface-alt px-5 py-4 text-sm text-ink-subtle">
                        <Info aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-brand" strokeWidth={1.75} />
                        <p>{t('portal.disclaimer')}</p>
                    </aside>
                </div>

                <aside className="order-2 space-y-5 lg:sticky lg:top-24 lg:self-start">
                    <div className="rounded-[var(--radius-lg)] border border-line bg-surface p-6 shadow-plate">
                        <p className="text-eyebrow text-ink-muted">{t('portal.record_details')}</p>
                        <div className="mt-5 space-y-4">
                            {number ? (
                                <PortalDetailRow
                                    icon={Hash}
                                    label={t('portal.field.reference_number')}
                                    value={number}
                                />
                            ) : null}
                            {actionDate ? (
                                <PortalDetailRow
                                    icon={CalendarDays}
                                    label={t('portal.field.date_of_action')}
                                    value={formatDateLong(actionDate)}
                                />
                            ) : null}
                            {effectivityDate ? (
                                <PortalDetailRow
                                    icon={CalendarCheck2}
                                    label={t('portal.field.effectivity_date')}
                                    value={formatDateLong(effectivityDate)}
                                />
                            ) : null}
                            {seriesYear ? (
                                <PortalDetailRow
                                    icon={CalendarDays}
                                    label={t('portal.field.series_year')}
                                    value={String(seriesYear)}
                                />
                            ) : null}
                            {publication.session ? (
                                <PortalDetailRow
                                    icon={FileText}
                                    label={t('portal.field.session')}
                                    value={publication.session}
                                />
                            ) : null}
                            {publication.committee ? (
                                <PortalDetailRow
                                    icon={Users}
                                    label={t('portal.field.committee')}
                                    value={publication.committee}
                                />
                            ) : null}
                        </div>
                        {publication.author ? (
                            <>
                                <Separator className="my-5" />
                                <p className="text-eyebrow text-ink-muted">{t('portal.authors')}</p>
                                <p className="mt-2.5 text-sm font-medium text-ink">{publication.author}</p>
                            </>
                        ) : null}
                    </div>

                    {related.length > 0 ? (
                        <div className="rounded-[var(--radius-lg)] border border-line bg-surface p-6 shadow-plate">
                            <p className="text-eyebrow text-ink-muted">{t('portal.same_committee')}</p>
                            <ul className="mt-4 divide-y divide-line">
                                {related.map((item) => (
                                    <li key={item.slug} className="py-3 first:pt-0 last:pb-0">
                                        <Link
                                            href={`/portal/documents/${item.slug}`}
                                            className="group -mx-2 flex items-start justify-between gap-2 rounded-[var(--radius-sm)] px-2 py-1.5 transition-colors hover:bg-surface-alt"
                                        >
                                            <div className="min-w-0">
                                                <p className="text-sm font-medium text-ink transition-colors group-hover:text-brand">
                                                    {item.title}
                                                </p>
                                                {recordNumber(item) ? (
                                                    <p className="mt-1 font-mono text-xs text-brand">
                                                        {recordNumber(item)}
                                                    </p>
                                                ) : null}
                                            </div>
                                            <ArrowUpRight
                                                aria-hidden="true"
                                                className="mt-0.5 size-4 shrink-0 text-ink-faint transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5 group-hover:text-brand"
                                                strokeWidth={1.75}
                                            />
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    ) : null}
                </aside>
            </PortalContainer>
        </PortalLayout>
    );
}
