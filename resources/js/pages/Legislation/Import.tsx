import { AuthorFields } from '@/components/legislation/AuthorFields';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field, fieldAria } from '@/components/ui/field';
import { FileDrop } from '@/components/ui/file-drop';
import { Input, Textarea } from '@/components/ui/input';
import { Notice } from '@/components/ui/notice';
import { PageHeader } from '@/components/ui/page-header';
import { Panel, PanelBody, PanelFoot, PanelHead, PanelSection, PanelTitle } from '@/components/ui/panel';
import { Progress } from '@/components/ui/progress';
import {
    Register,
    RegisterBody,
    RegisterCell,
    RegisterCellPrimary,
    RegisterEmpty,
    RegisterHead,
    RegisterHeadCell,
    RegisterOpenLink,
    RegisterRow,
} from '@/components/ui/register';
import { SimpleSelect } from '@/components/ui/select';
import { StatusChip, type StatusTone } from '@/components/ui/status';
import { SummaryCard, SummaryGrid } from '@/components/ui/summary-card';
import { TableCell } from '@/components/ui/table';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/AppLayout';
import { useFormatters } from '@/lib/format';
import { useTranslations } from '@/lib/i18n';
import {
    extractYearFromDate,
    getLegislationDateWarnings,
    parseLegislationFilename,
} from '@/lib/legislationFilename';
import { Link, router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    Check,
    FileArchive,
    FileSpreadsheet,
    FileText,
    FileWarning,
    Link2,
    Loader2,
    Pencil,
    RotateCcw,
    Upload,
} from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';
import { toast } from 'sonner';

type PreviewRowFields = {
    ordinance_number?: string | null;
    resolution_number?: string | null;
    series_year?: string | null;
    title?: string | null;
    status?: string | null;
    purpose?: string | null;
    author?: string | null;
    co_authors?: string[];
    enacted_on?: string | null;
    adopted_on?: string | null;
    effectivity_date?: string | null;
    approving_authority?: string | null;
    category?: string | null;
    transmitted_on?: string | null;
    transmitted_to?: string | null;
};

type PreviewRow = {
    line?: number;
    number?: string;
    series_year?: number | null;
    title?: string;
    status?: string;
    author?: string | null;
    co_authors?: string[];
    warnings?: string[];
    manually_paired?: boolean;
    filename?: string;
    reason?: string;
    existing_number?: string;
    entry?: string;
    fields?: PreviewRowFields;
};

type Preview = {
    matched: PreviewRow[];
    unmatched_rows: PreviewRow[];
    unmatched_files: PreviewRow[];
    duplicates: PreviewRow[];
    invalid: PreviewRow[];
    counts: {
        matched: number;
        unmatched_rows: number;
        unmatched_files: number;
        duplicates: number;
        invalid: number;
        warnings?: number;
    };
};

type Result = {
    created: number;
    skipped: number;
    failed: { number?: string; reason?: string; message?: string }[];
};

type BatchInfo = {
    id: string;
    status: string;
    csv_filename: string;
    zip_filename: string;
    total_count: number;
    processed_count: number;
    created_count: number;
    failed_count: number;
    progress_percent: number;
    error_message: string | null;
    started_at: string | null;
    finished_at: string | null;
    committed_at: string | null;
};

type RecentBatch = {
    id: string;
    status: string;
    csv_filename: string;
    zip_filename: string;
    total_count: number;
    processed_count: number;
    created_count: number;
    failed_count: number;
    progress_percent: number;
    created_at: string | null;
    show_url: string;
};

type Props = {
    kind: 'ordinance' | 'resolution';
    batch: BatchInfo | null;
    preview: Preview | null;
    result: Result | null;
    recentBatches?: RecentBatch[];
    authorSuggestions: string[];
    maxCsvKb: number;
    maxZipKb: number;
    maxPdfKb: number;
    templateUrl: string;
    storeUrl: string;
    singleStoreUrl: string;
    statusUrl?: string;
    updateUrl?: string;
    commitUrl?: string;
    indexUrl: string;
};

const ORDINANCE_STATUSES = ['draft', 'pending', 'enacted', 'vetoed', 'repealed'] as const;
const RESOLUTION_STATUSES = ['draft', 'pending', 'adopted', 'withdrawn'] as const;
const RESOLUTION_CATEGORIES = ['commendation', 'authorization', 'request', 'policy', 'appropriation'] as const;

export default function LegislationImport({
    kind,
    batch,
    preview,
    result,
    recentBatches = [],
    authorSuggestions,
    maxCsvKb,
    maxZipKb,
    maxPdfKb,
    templateUrl,
    storeUrl,
    singleStoreUrl,
    statusUrl,
    updateUrl,
    commitUrl,
    indexUrl,
}: Props) {
    const { t } = useTranslations();
    const { formatRelative } = useFormatters();
    const isOrdinance = kind === 'ordinance';
    const [liveBatch, setLiveBatch] = useState<BatchInfo | null>(batch);
    const activeBatch = liveBatch ?? batch;
    const committed = activeBatch?.status === 'committed';
    const running = activeBatch?.status === 'queued' || activeBatch?.status === 'processing';
    const failedBatch = activeBatch?.status === 'failed';
    const csvMaxMb = kbToMb(maxCsvKb);
    const zipMaxMb = kbToMb(maxZipKb);
    const pdfMaxMb = kbToMb(maxPdfKb);
    const statuses = isOrdinance ? ORDINANCE_STATUSES : RESOLUTION_STATUSES;
    const numberField = isOrdinance ? 'ordinance_number' : 'resolution_number';
    const primaryDateField = isOrdinance ? 'enacted_on' : 'adopted_on';

    useEffect(() => {
        setLiveBatch(batch);
    }, [batch]);

    useEffect(() => {
        if (!activeBatch || !statusUrl) {
            return;
        }

        if (activeBatch.status !== 'queued' && activeBatch.status !== 'processing') {
            return;
        }

        let cancelled = false;

        const poll = async () => {
            try {
                const response = await fetch(statusUrl, {
                    headers: { Accept: 'application/json' },
                });

                if (!response.ok || cancelled) {
                    return;
                }

                const payload = (await response.json()) as BatchInfo & { result?: Result | null };

                if (cancelled) {
                    return;
                }

                setLiveBatch(payload);

                if (payload.status === 'committed') {
                    toast.success(
                        t('legislation.import_toast_completed', {
                            created: payload.created_count,
                            failed: payload.failed_count,
                        }),
                    );
                    router.reload({ only: ['batch', 'preview', 'result', 'recentBatches'] });
                } else if (payload.status === 'failed') {
                    toast.error(t('legislation.import_toast_failed'));
                    router.reload({ only: ['batch', 'preview', 'result', 'recentBatches'] });
                }
            } catch {
                // Ignore transient network errors; next poll retries automatically.
            }
        };

        const interval = window.setInterval(poll, 1500);

        return () => {
            cancelled = true;
            window.clearInterval(interval);
        };
    }, [activeBatch?.id, activeBatch?.status, statusUrl, t]);

    const bulkForm = useForm<{ csv: File | null; zip: File | null }>({
        csv: null,
        zip: null,
    });

    const singleForm = useForm({
        file: null as File | null,
        ordinance_number: '',
        resolution_number: '',
        series_year: new Date().getFullYear(),
        title: '',
        status: isOrdinance ? 'enacted' : 'adopted',
        author: '',
        co_authors: [] as string[],
        purpose: '',
        enacted_on: '',
        adopted_on: '',
        effectivity_date: '',
        approving_authority: '',
        category: '',
        transmitted_on: '',
        transmitted_to: '',
    });

    const [numberEdited, setNumberEdited] = useState(false);
    const [yearEdited, setYearEdited] = useState(false);

    function takeSinglePdf(file: File | null) {
        singleForm.setData('file', file);

        if (file && file.size > maxPdfKb * 1024) {
            singleForm.setError('file', t('legislation.import_file_too_large', { max: pdfMaxMb }));

            return;
        }

        singleForm.clearErrors('file');

        if (!file) {
            return;
        }

        const parsed = parseLegislationFilename(file.name, kind);

        if (parsed.number && (!numberEdited || singleForm.data[numberField] === '')) {
            singleForm.setData(numberField, parsed.number);
        }

        if (parsed.seriesYear && !yearEdited) {
            singleForm.setData('series_year', parsed.seriesYear);
        }
    }

    function submitSingle(event: FormEvent) {
        event.preventDefault();

        if (singleForm.data.file && singleForm.data.file.size > maxPdfKb * 1024) {
            singleForm.setError('file', t('legislation.import_file_too_large', { max: pdfMaxMb }));

            return;
        }

        if (singleForm.errors.file) {
            return;
        }

        singleForm.transform((data) => {
            const shared = {
                file: data.file,
                series_year: data.series_year,
                title: data.title,
                status: data.status,
                author: data.author.trim() || null,
                co_authors: data.co_authors,
                purpose: data.purpose.trim() || null,
                effectivity_date: data.effectivity_date || null,
            };

            if (isOrdinance) {
                return {
                    ...shared,
                    ordinance_number: data.ordinance_number.trim(),
                    enacted_on: data.enacted_on || null,
                    approving_authority: data.approving_authority.trim() || null,
                };
            }

            return {
                ...shared,
                resolution_number: data.resolution_number.trim(),
                category: data.category || null,
                adopted_on: data.adopted_on || null,
                transmitted_on: data.transmitted_on || null,
                transmitted_to: data.transmitted_to.trim() || null,
            };
        });

        singleForm.post(singleStoreUrl, { forceFormData: true });
    }

    function takeCsv(file: File | null) {
        bulkForm.setData('csv', file);

        if (file && file.size > maxCsvKb * 1024) {
            bulkForm.setError('csv', t('legislation.import_file_too_large', { max: csvMaxMb }));

            return;
        }

        bulkForm.clearErrors('csv');
    }

    function takeZip(file: File | null) {
        bulkForm.setData('zip', file);

        if (file && file.size > maxZipKb * 1024) {
            bulkForm.setError('zip', t('legislation.import_file_too_large', { max: zipMaxMb }));

            return;
        }

        bulkForm.clearErrors('zip');
    }

    function submitPreview(event: FormEvent) {
        event.preventDefault();

        if (bulkForm.data.csv && bulkForm.data.csv.size > maxCsvKb * 1024) {
            bulkForm.setError('csv', t('legislation.import_file_too_large', { max: csvMaxMb }));

            return;
        }

        if (bulkForm.data.zip && bulkForm.data.zip.size > maxZipKb * 1024) {
            bulkForm.setError('zip', t('legislation.import_file_too_large', { max: zipMaxMb }));

            return;
        }

        if (bulkForm.errors.csv || bulkForm.errors.zip) {
            return;
        }

        bulkForm.post(storeUrl, { forceFormData: true });
    }

    function submitCommit() {
        if (!commitUrl || committed || running) {
            return;
        }

        router.post(commitUrl);
    }

    const singleWarnings = getLegislationDateWarnings({
        seriesYear: singleForm.data.series_year,
        primaryDate: singleForm.data[primaryDateField],
        effectivityDate: singleForm.data.effectivity_date,
    });

    const singleNumberError = isOrdinance
        ? singleForm.errors.ordinance_number
        : singleForm.errors.resolution_number;
    const singlePrimaryDateError = isOrdinance
        ? singleForm.errors.enacted_on
        : singleForm.errors.adopted_on;

    return (
        <AppLayout title={t(isOrdinance ? 'legislation.import_ordinances' : 'legislation.import_resolutions')}>
            <div className="mx-auto flex max-w-5xl flex-col gap-5">
                <PageHeader
                    title={t(isOrdinance ? 'legislation.import_ordinances' : 'legislation.import_resolutions')}
                    description={t(
                        isOrdinance ? 'legislation.import_ordinances_subtitle' : 'legislation.import_resolutions_subtitle',
                    )}
                    actions={
                        <Button variant="ghost" asChild>
                            <Link href={indexUrl}>{t('legislation.cancel')}</Link>
                        </Button>
                    }
                />

                <Notice tone="info">{t('legislation.import_notice')}</Notice>

                {running && activeBatch ? (
                    <Panel>
                        <PanelBody className="space-y-3 p-5">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="flex items-center gap-2">
                                    <Loader2 aria-hidden="true" className="size-4 animate-spin text-accent" />
                                    <h2 className="text-sm font-semibold text-ink">
                                        {activeBatch.status === 'queued'
                                            ? t('legislation.import_queued_title')
                                            : t('legislation.import_processing_title')}
                                    </h2>
                                </div>
                                <StatusChip tone={toneForBatchStatus(activeBatch.status)} size="sm">
                                    {t(`legislation.import_status_${activeBatch.status}`)}
                                </StatusChip>
                            </div>

                            <Progress value={activeBatch.progress_percent} />

                            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-ink-muted">
                                <span className="font-mono">
                                    {t('legislation.import_progress_counts', {
                                        processed: activeBatch.processed_count,
                                        total: activeBatch.total_count,
                                        percent: activeBatch.progress_percent,
                                        created: activeBatch.created_count,
                                        failed: activeBatch.failed_count,
                                    })}
                                </span>
                                <span>{t('legislation.import_processing_hint')}</span>
                            </div>
                        </PanelBody>
                    </Panel>
                ) : null}

                {failedBatch && activeBatch ? (
                    <Notice tone="danger">
                        <p className="font-semibold">{t('legislation.import_failed_title')}</p>
                        {activeBatch.error_message ? (
                            <p className="mt-1 text-xs opacity-90">{activeBatch.error_message}</p>
                        ) : null}
                    </Notice>
                ) : null}

                {committed && result ? (
                    <Notice tone="info">
                        <p>
                            {t('legislation.import_result', {
                                created: result.created,
                                skipped: result.skipped,
                                failed: result.failed.length,
                            })}
                        </p>
                        {result.failed.length > 0 ? (
                            <ul className="mt-2 list-disc space-y-0.5 pl-5 text-xs">
                                {result.failed.map((item, idx) => (
                                    <li key={`${item.number ?? 'failed'}-${idx}`}>
                                        <span className="font-mono">{item.number ?? '—'}</span>
                                        {item.message || item.reason ? ` — ${item.message ?? item.reason}` : ''}
                                    </li>
                                ))}
                            </ul>
                        ) : null}
                    </Notice>
                ) : null}

                {activeBatch === null ? (
                    <>
                    <Tabs defaultValue="single">
                        <TabsList>
                            <TabsTrigger value="single">
                                <FileText aria-hidden="true" />
                                {t('legislation.import_mode_single')}
                            </TabsTrigger>
                            <TabsTrigger value="bulk">
                                <FileArchive aria-hidden="true" />
                                {t('legislation.import_mode_bulk')}
                            </TabsTrigger>
                        </TabsList>

                        <TabsContent value="single">
                            <Panel>
                                <form onSubmit={submitSingle}>
                                    <PanelSection className="space-y-4">
                                        <div>
                                            <h2 className="text-sm font-semibold text-ink">
                                                {t('legislation.import_single_title')}
                                            </h2>
                                            <p className="mt-1 text-sm text-ink-muted">
                                                {t('legislation.import_single_hint')}
                                            </p>
                                        </div>

                                        <Field
                                            id="single_pdf"
                                            label={t('legislation.import_single_pdf')}
                                            hint={t('legislation.import_single_pdf_hint', { max: pdfMaxMb })}
                                            error={singleForm.errors.file}
                                            required
                                        >
                                            <FileDrop
                                                id="single_pdf"
                                                file={singleForm.data.file}
                                                onFileChange={takeSinglePdf}
                                                accept=".pdf,application/pdf"
                                                invalid={Boolean(singleForm.errors.file)}
                                                dropLabel={t('legislation.import_single_pdf_drop')}
                                                browseLabel={t('legislation.import_browse')}
                                                replaceLabel={t('legislation.import_replace')}
                                                removeLabel={t('legislation.import_remove')}
                                                emptyHint={t('legislation.import_single_pdf_empty')}
                                                icon={FileText}
                                            />
                                        </Field>

                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <Field
                                                id="single_number"
                                                label={t('legislation.number')}
                                                hint={t(
                                                    isOrdinance
                                                        ? 'legislation.number_hint'
                                                        : 'legislation.number_hint_resolution',
                                                )}
                                                error={singleNumberError}
                                                required
                                            >
                                                <Input
                                                    {...fieldAria('single_number', { error: singleNumberError })}
                                                    value={singleForm.data[numberField]}
                                                    onChange={(event) => {
                                                        setNumberEdited(true);
                                                        singleForm.setData(numberField, event.target.value);
                                                    }}
                                                    required
                                                    autoComplete="off"
                                                    className="font-mono"
                                                    placeholder={t('legislation.number_placeholder')}
                                                />
                                            </Field>

                                            <Field
                                                id="single_series_year"
                                                label={t('legislation.year')}
                                                hint={t(
                                                    isOrdinance
                                                        ? 'legislation.year_hint'
                                                        : 'legislation.year_hint_resolution',
                                                )}
                                                error={singleForm.errors.series_year}
                                                required
                                            >
                                                <Input
                                                    {...fieldAria('single_series_year', {
                                                        error: singleForm.errors.series_year,
                                                    })}
                                                    type="number"
                                                    min={1900}
                                                    max={2100}
                                                    value={singleForm.data.series_year}
                                                    onChange={(event) => {
                                                        setYearEdited(true);
                                                        singleForm.setData('series_year', Number(event.target.value));
                                                    }}
                                                    required
                                                />
                                            </Field>
                                        </div>

                                        <Field
                                            id="single_title"
                                            label={t('legislation.title')}
                                            error={singleForm.errors.title}
                                            required
                                        >
                                            <Input
                                                {...fieldAria('single_title', { error: singleForm.errors.title })}
                                                value={singleForm.data.title}
                                                onChange={(event) => singleForm.setData('title', event.target.value)}
                                                required
                                                autoComplete="off"
                                                placeholder={t(
                                                    isOrdinance
                                                        ? 'legislation.title_placeholder'
                                                        : 'legislation.title_placeholder_resolution',
                                                )}
                                            />
                                        </Field>

                                        <AuthorFields
                                            idPrefix="single"
                                            author={singleForm.data.author}
                                            coAuthors={singleForm.data.co_authors}
                                            suggestions={authorSuggestions}
                                            onAuthorChange={(value) => singleForm.setData('author', value)}
                                            onCoAuthorsChange={(value) => singleForm.setData('co_authors', value)}
                                            authorError={singleForm.errors.author}
                                            coAuthorsError={singleForm.errors.co_authors}
                                        />

                                        <div className="grid gap-4 sm:grid-cols-3">
                                            <Field
                                                id="single_status"
                                                label={t('legislation.status')}
                                                error={singleForm.errors.status}
                                                required
                                            >
                                                <SimpleSelect
                                                    id="single_status"
                                                    value={singleForm.data.status}
                                                    onValueChange={(value) => singleForm.setData('status', value)}
                                                    items={statuses.map((status) => ({
                                                        value: status,
                                                        label: t(`legislation.status_${status}`),
                                                    }))}
                                                />
                                            </Field>

                                            <Field
                                                id="single_primary_date"
                                                label={t(isOrdinance ? 'legislation.enacted_on' : 'legislation.adopted_on')}
                                                error={singlePrimaryDateError}
                                            >
                                                <Input
                                                    {...fieldAria('single_primary_date', {
                                                        error: singlePrimaryDateError,
                                                    })}
                                                    type="date"
                                                    value={singleForm.data[primaryDateField]}
                                                    onChange={(event) => {
                                                        const value = event.target.value;
                                                        singleForm.setData(primaryDateField, value);

                                                        if (!yearEdited) {
                                                            const extracted = extractYearFromDate(value);

                                                            if (extracted !== null) {
                                                                singleForm.setData('series_year', extracted);
                                                            }
                                                        }
                                                    }}
                                                />
                                            </Field>

                                            <Field
                                                id="single_effectivity_date"
                                                label={t('legislation.effectivity_date')}
                                                error={singleForm.errors.effectivity_date}
                                            >
                                                <Input
                                                    {...fieldAria('single_effectivity_date', {
                                                        error: singleForm.errors.effectivity_date,
                                                    })}
                                                    type="date"
                                                    value={singleForm.data.effectivity_date}
                                                    onChange={(event) =>
                                                        singleForm.setData('effectivity_date', event.target.value)
                                                    }
                                                />
                                            </Field>
                                        </div>

                                        {singleWarnings.map((warning) => (
                                            <Notice key={warning} tone="caution" compact>
                                                {t(`legislation.warning_${warning}`)}
                                            </Notice>
                                        ))}

                                        {isOrdinance ? (
                                            <Field
                                                id="single_approving_authority"
                                                label={t('legislation.approving_authority')}
                                                hint={t('legislation.approving_authority_hint')}
                                                error={singleForm.errors.approving_authority}
                                            >
                                                <Input
                                                    {...fieldAria('single_approving_authority', {
                                                        error: singleForm.errors.approving_authority,
                                                    })}
                                                    value={singleForm.data.approving_authority}
                                                    onChange={(event) =>
                                                        singleForm.setData('approving_authority', event.target.value)
                                                    }
                                                    placeholder={t('legislation.approving_authority_placeholder')}
                                                />
                                            </Field>
                                        ) : (
                                            <div className="grid gap-4 sm:grid-cols-3">
                                                <Field
                                                    id="single_category"
                                                    label={t('legislation.category')}
                                                    error={singleForm.errors.category}
                                                >
                                                    <SimpleSelect
                                                        id="single_category"
                                                        value={singleForm.data.category}
                                                        onValueChange={(value) => singleForm.setData('category', value)}
                                                        noneLabel={t('legislation.category_none')}
                                                        items={RESOLUTION_CATEGORIES.map((category) => ({
                                                            value: category,
                                                            label: t(`legislation.category_${category}`),
                                                        }))}
                                                    />
                                                </Field>

                                                <Field
                                                    id="single_transmitted_on"
                                                    label={t('legislation.transmitted_on')}
                                                    error={singleForm.errors.transmitted_on}
                                                >
                                                    <Input
                                                        {...fieldAria('single_transmitted_on', {
                                                            error: singleForm.errors.transmitted_on,
                                                        })}
                                                        type="date"
                                                        value={singleForm.data.transmitted_on}
                                                        onChange={(event) =>
                                                            singleForm.setData('transmitted_on', event.target.value)
                                                        }
                                                    />
                                                </Field>

                                                <Field
                                                    id="single_transmitted_to"
                                                    label={t('legislation.transmitted_to')}
                                                    error={singleForm.errors.transmitted_to}
                                                >
                                                    <Input
                                                        {...fieldAria('single_transmitted_to', {
                                                            error: singleForm.errors.transmitted_to,
                                                        })}
                                                        value={singleForm.data.transmitted_to}
                                                        onChange={(event) =>
                                                            singleForm.setData('transmitted_to', event.target.value)
                                                        }
                                                    />
                                                </Field>
                                            </div>
                                        )}

                                        <Field
                                            id="single_purpose"
                                            label={t('legislation.purpose')}
                                            error={singleForm.errors.purpose}
                                        >
                                            <Textarea
                                                {...fieldAria('single_purpose', { error: singleForm.errors.purpose })}
                                                value={singleForm.data.purpose}
                                                onChange={(event) => singleForm.setData('purpose', event.target.value)}
                                                rows={3}
                                                placeholder={t(
                                                    isOrdinance
                                                        ? 'legislation.purpose_placeholder'
                                                        : 'legislation.purpose_placeholder_resolution',
                                                )}
                                            />
                                        </Field>
                                    </PanelSection>

                                    <PanelFoot>
                                        <div className="ml-auto flex gap-2">
                                            <Button variant="ghost" asChild>
                                                <Link href={indexUrl}>{t('legislation.cancel')}</Link>
                                            </Button>
                                            <Button variant="primary" type="submit" disabled={singleForm.processing}>
                                                <Upload aria-hidden="true" strokeWidth={1.75} />
                                                {singleForm.processing
                                                    ? t('legislation.import_single_submitting')
                                                    : t('legislation.import_single_submit')}
                                            </Button>
                                        </div>
                                    </PanelFoot>
                                </form>
                            </Panel>
                        </TabsContent>

                        <TabsContent value="bulk">
                            <Panel>
                                <form onSubmit={submitPreview}>
                                    <PanelSection className="space-y-4">
                                        <div>
                                            <h2 className="text-sm font-semibold text-ink">
                                                {t('legislation.import_files')}
                                            </h2>
                                            <p className="mt-1 text-sm text-ink-muted">
                                                {t('legislation.import_files_hint')}
                                            </p>
                                        </div>

                                        <Field
                                            id="csv"
                                            label={t('legislation.import_csv')}
                                            hint={t('legislation.import_csv_hint', { max: csvMaxMb })}
                                            error={bulkForm.errors.csv}
                                            required
                                        >
                                            <FileDrop
                                                id="csv"
                                                file={bulkForm.data.csv}
                                                onFileChange={takeCsv}
                                                accept=".csv,text/csv"
                                                invalid={Boolean(bulkForm.errors.csv)}
                                                dropLabel={t('legislation.import_csv_drop')}
                                                browseLabel={t('legislation.import_browse')}
                                                replaceLabel={t('legislation.import_replace')}
                                                removeLabel={t('legislation.import_remove')}
                                                emptyHint={t('legislation.import_csv_empty')}
                                                icon={FileSpreadsheet}
                                            />
                                        </Field>

                                        <Field
                                            id="zip"
                                            label={t('legislation.import_zip')}
                                            hint={t('legislation.import_zip_hint', { max: zipMaxMb })}
                                            error={bulkForm.errors.zip}
                                            required
                                        >
                                            <FileDrop
                                                id="zip"
                                                file={bulkForm.data.zip}
                                                onFileChange={takeZip}
                                                accept=".zip,application/zip"
                                                invalid={Boolean(bulkForm.errors.zip)}
                                                dropLabel={t('legislation.import_zip_drop')}
                                                browseLabel={t('legislation.import_browse')}
                                                replaceLabel={t('legislation.import_replace')}
                                                removeLabel={t('legislation.import_remove')}
                                                emptyHint={t('legislation.import_zip_empty')}
                                                icon={FileArchive}
                                            />
                                        </Field>
                                    </PanelSection>

                                    <PanelFoot>
                                        <Button variant="ghost" asChild>
                                            <a href={templateUrl}>{t('legislation.import_download_template')}</a>
                                        </Button>
                                        <div className="ml-auto flex gap-2">
                                            <Button variant="ghost" asChild>
                                                <Link href={indexUrl}>{t('legislation.cancel')}</Link>
                                            </Button>
                                            <Button variant="primary" type="submit" disabled={bulkForm.processing}>
                                                <Upload aria-hidden="true" strokeWidth={1.75} />
                                                {bulkForm.processing
                                                    ? t('legislation.import_previewing')
                                                    : t('legislation.import_preview')}
                                            </Button>
                                        </div>
                                    </PanelFoot>
                                </form>
                            </Panel>
                        </TabsContent>
                    </Tabs>

                    {recentBatches.length > 0 ? (
                        <Panel>
                            <PanelHead sunk>
                                <PanelTitle>{t('legislation.import_recent_title')}</PanelTitle>
                            </PanelHead>
                            <PanelBody className="px-0 py-0">
                                <p className="border-b border-line px-5 py-3 text-sm text-ink-muted">
                                    {t('legislation.import_recent_hint')}
                                </p>
                                <Register caption={t('legislation.import_recent_title')} flush minWidth="38rem">
                                    <RegisterHead>
                                        <RegisterHeadCell>{t('legislation.import_csv')}</RegisterHeadCell>
                                        <RegisterHeadCell>{t('legislation.status')}</RegisterHeadCell>
                                        <RegisterHeadCell>{t('legislation.import_progress_label')}</RegisterHeadCell>
                                        <RegisterHeadCell align="right">
                                            <span className="sr-only">{t('register.row_actions')}</span>
                                        </RegisterHeadCell>
                                    </RegisterHead>
                                    <RegisterBody>
                                        {recentBatches.map((item) => (
                                            <RegisterRow key={item.id}>
                                                <RegisterCellPrimary href={item.show_url} secondary={item.zip_filename}>
                                                    {item.csv_filename}
                                                </RegisterCellPrimary>
                                                <RegisterCell nowrap>
                                                    <StatusChip tone={toneForBatchStatus(item.status)} size="sm">
                                                        {t(`legislation.import_status_${item.status}`)}
                                                    </StatusChip>
                                                </RegisterCell>
                                                <RegisterCell className="text-xs text-ink-muted" nowrap>
                                                    <span className="font-mono">
                                                        {item.processed_count}/{item.total_count} ({item.progress_percent}%)
                                                    </span>
                                                    {item.created_at ? (
                                                        <span className="ml-2 text-ink-subtle">
                                                            · {formatRelative(item.created_at)}
                                                        </span>
                                                    ) : null}
                                                </RegisterCell>
                                                <RegisterCell align="right" nowrap>
                                                    <RegisterOpenLink href={item.show_url}>
                                                        {t('legislation.open')}
                                                    </RegisterOpenLink>
                                                </RegisterCell>
                                            </RegisterRow>
                                        ))}
                                    </RegisterBody>
                                </Register>
                            </PanelBody>
                        </Panel>
                    ) : null}
                    </>
                ) : preview ? (
                    <>
                        <SummaryGrid>
                            <SummaryCard label={t('legislation.import_stat_matched')} value={preview.counts.matched} icon={Link2} />
                            <SummaryCard
                                label={t('legislation.import_stat_unmatched_rows')}
                                value={preview.counts.unmatched_rows}
                                icon={FileWarning}
                            />
                            <SummaryCard
                                label={t('legislation.import_stat_unmatched_files')}
                                value={preview.counts.unmatched_files}
                                icon={FileArchive}
                            />
                            <SummaryCard
                                label={t('legislation.import_stat_duplicates')}
                                value={preview.counts.duplicates}
                                icon={FileSpreadsheet}
                            />
                        </SummaryGrid>

                        {(preview.counts.warnings ?? 0) > 0 ? (
                            <Notice tone="caution">
                                {t('legislation.import_warnings_notice', { count: preview.counts.warnings ?? 0 })}
                            </Notice>
                        ) : null}

                        <PreviewTable
                            kind={kind}
                            title={t('legislation.import_matched')}
                            hint={t('legislation.import_matched_hint')}
                            caption={t('legislation.import_matched')}
                            rows={preview.matched}
                            empty={t('legislation.import_matched_empty')}
                            showFile
                            showAuthors
                            editable={!committed && !running && Boolean(updateUrl)}
                            allowUnpair={!committed && !running && Boolean(updateUrl)}
                            updateUrl={updateUrl}
                            authorSuggestions={authorSuggestions}
                        />

                        <PreviewTable
                            kind={kind}
                            title={t('legislation.import_unmatched_rows')}
                            hint={t('legislation.import_unmatched_rows_hint')}
                            caption={t('legislation.import_unmatched_rows')}
                            rows={preview.unmatched_rows}
                            empty={t('legislation.import_section_empty')}
                            showReason
                            showAuthors
                            editable={!committed && !running && Boolean(updateUrl)}
                            pairableFiles={!committed && !running && updateUrl ? preview.unmatched_files : []}
                            updateUrl={updateUrl}
                            authorSuggestions={authorSuggestions}
                        />

                        <PreviewTable
                            kind={kind}
                            title={t('legislation.import_unmatched_files')}
                            hint={t('legislation.import_unmatched_files_hint')}
                            caption={t('legislation.import_unmatched_files')}
                            rows={preview.unmatched_files}
                            empty={t('legislation.import_section_empty')}
                            showFile
                            showReason
                            filenameAsPrimary
                        />

                        <PreviewTable
                            kind={kind}
                            title={t('legislation.import_duplicates')}
                            hint={t('legislation.import_duplicates_hint')}
                            caption={t('legislation.import_duplicates')}
                            rows={preview.duplicates}
                            empty={t('legislation.import_section_empty')}
                            showFile
                        />

                        <PreviewTable
                            kind={kind}
                            title={t('legislation.import_invalid')}
                            hint={t('legislation.import_invalid_hint')}
                            caption={t('legislation.import_invalid')}
                            rows={preview.invalid}
                            empty={t('legislation.import_section_empty')}
                            showReason
                            editable={!committed && !running && Boolean(updateUrl)}
                            updateUrl={updateUrl}
                            authorSuggestions={authorSuggestions}
                        />

                        <Panel>
                            <PanelFoot>
                                <Button variant="ghost" asChild>
                                    <Link href={isOrdinance ? '/ordinances/import' : '/resolutions/import'}>
                                        {t('legislation.import_another')}
                                    </Link>
                                </Button>
                                <div className="ml-auto flex gap-2">
                                    <Button variant="ghost" asChild>
                                        <Link href={indexUrl}>{t('legislation.back')}</Link>
                                    </Button>
                                    {committed ? (
                                        <Button variant="primary" asChild>
                                            <Link href={indexUrl}>
                                                <Check aria-hidden="true" strokeWidth={1.75} />
                                                {t('legislation.import_view_register')}
                                            </Link>
                                        </Button>
                                    ) : failedBatch ? (
                                        <Button
                                            variant="primary"
                                            type="button"
                                            onClick={submitCommit}
                                            disabled={preview.counts.matched === 0}
                                        >
                                            <RotateCcw aria-hidden="true" strokeWidth={1.75} />
                                            {t('legislation.import_retry')}
                                        </Button>
                                    ) : (
                                        <Button
                                            variant="primary"
                                            type="button"
                                            onClick={submitCommit}
                                            disabled={running || preview.counts.matched === 0}
                                        >
                                            {running
                                                ? t('legislation.import_processing_title')
                                                : t('legislation.import_commit', { count: preview.counts.matched })}
                                        </Button>
                                    )}
                                </div>
                            </PanelFoot>
                        </Panel>
                    </>
                ) : null}
            </div>
        </AppLayout>
    );
}

function toneForBatchStatus(status: string): StatusTone {
    switch (status) {
        case 'queued':
        case 'processing':
            return 'moving';
        case 'committed':
            return 'final';
        case 'failed':
            return 'blocked';
        default:
            return 'draft';
    }
}

function kbToMb(kb: number): number {
    return Math.max(1, Math.round(kb / 1024));
}

function PreviewTable({
    kind,
    title,
    hint,
    caption,
    rows,
    empty,
    showFile = false,
    showReason = false,
    showAuthors = false,
    filenameAsPrimary = false,
    editable = false,
    allowUnpair = false,
    pairableFiles = [],
    updateUrl,
    authorSuggestions = [],
}: {
    kind: 'ordinance' | 'resolution';
    title: string;
    hint: string;
    caption: string;
    rows: PreviewRow[];
    empty: string;
    showFile?: boolean;
    showReason?: boolean;
    showAuthors?: boolean;
    filenameAsPrimary?: boolean;
    editable?: boolean;
    allowUnpair?: boolean;
    pairableFiles?: PreviewRow[];
    updateUrl?: string;
    authorSuggestions?: string[];
}) {
    const { t } = useTranslations();
    const [editingLine, setEditingLine] = useState<number | null>(null);
    const [savingLine, setSavingLine] = useState<number | null>(null);

    const hasPairingColumn = Boolean(updateUrl && pairableFiles.length > 0);
    const hasActionsColumn = editable || hasPairingColumn || allowUnpair;

    const colSpan =
        2 +
        (showAuthors ? 1 : 0) +
        (showFile && !filenameAsPrimary ? 1 : 0) +
        (showReason ? 1 : 0) +
        (hasActionsColumn ? 1 : 0);

    function pairFile(line: number, entry: string) {
        if (!updateUrl || !entry) {
            return;
        }

        setSavingLine(line);
        router.patch(
            updateUrl,
            {
                line,
                paired_entry: entry,
                update_pairing: true,
            },
            {
                preserveScroll: true,
                onFinish: () => setSavingLine(null),
            },
        );
    }

    function unpairFile(line: number) {
        if (!updateUrl) {
            return;
        }

        setSavingLine(line);
        router.patch(
            updateUrl,
            {
                line,
                paired_entry: null,
                update_pairing: true,
            },
            {
                preserveScroll: true,
                onFinish: () => setSavingLine(null),
            },
        );
    }

    return (
        <Panel>
            <PanelHead sunk>
                <PanelTitle>{title}</PanelTitle>
            </PanelHead>
            <PanelBody className="px-0 py-0">
                <p className="border-b border-line px-5 py-3 text-sm text-ink-muted">{hint}</p>
                <Register caption={caption} flush minWidth="44rem">
                    <RegisterHead>
                        <RegisterHeadCell>{t('legislation.number')}</RegisterHeadCell>
                        <RegisterHeadCell>{t('legislation.title')}</RegisterHeadCell>
                        {showAuthors ? (
                            <RegisterHeadCell>{t('legislation.import_authors_column')}</RegisterHeadCell>
                        ) : null}
                        {showFile && !filenameAsPrimary ? (
                            <RegisterHeadCell>{t('legislation.import_file')}</RegisterHeadCell>
                        ) : null}
                        {showReason ? <RegisterHeadCell>{t('legislation.import_reason')}</RegisterHeadCell> : null}
                        {hasActionsColumn ? (
                            <RegisterHeadCell align="right">
                                <span className="sr-only">{t('register.row_actions')}</span>
                            </RegisterHeadCell>
                        ) : null}
                    </RegisterHead>
                    <RegisterBody>
                        {rows.length === 0 ? (
                            <RegisterEmpty colSpan={colSpan}>{empty}</RegisterEmpty>
                        ) : (
                            rows.flatMap((row, index) => {
                                const rowKey = `${row.line ?? row.filename ?? 'row'}-${index}`;
                                const isEditing = editingLine !== null && row.line === editingLine;
                                const authorParts = [
                                    row.author,
                                    ...(row.co_authors ?? []),
                                ].filter((value): value is string => Boolean(value));

                                const mainRow = (
                                    <RegisterRow key={rowKey}>
                                        <RegisterCell className="font-mono text-xs" nowrap>
                                            <div>
                                                {filenameAsPrimary
                                                    ? (row.filename ?? '—')
                                                    : (row.number ?? '—')}
                                            </div>
                                            {!filenameAsPrimary && row.series_year ? (
                                                <div className="text-2xs text-ink-subtle">{row.series_year}</div>
                                            ) : null}
                                        </RegisterCell>
                                        <RegisterCell>
                                            <RegisterCellPrimary>
                                                {filenameAsPrimary
                                                    ? (row.number ?? row.entry ?? '—')
                                                    : (row.title ?? '—')}
                                            </RegisterCellPrimary>
                                            {row.warnings && row.warnings.length > 0 ? (
                                                <div className="mt-1 flex flex-wrap gap-1">
                                                    {row.warnings.map((warning) => (
                                                        <Badge key={warning} variant="warning">
                                                            <AlertTriangle aria-hidden="true" />
                                                            {t(`legislation.warning_${warning}`)}
                                                        </Badge>
                                                    ))}
                                                </div>
                                            ) : null}
                                        </RegisterCell>
                                        {showAuthors ? (
                                            <RegisterCell className="text-xs text-ink-muted">
                                                {authorParts.length > 0 ? authorParts.join(', ') : '—'}
                                            </RegisterCell>
                                        ) : null}
                                        {showFile && !filenameAsPrimary ? (
                                            <RegisterCell className="text-xs text-ink-muted">
                                                <div>{row.filename ?? '—'}</div>
                                                {row.manually_paired ? (
                                                    <Badge variant="outline" className="mt-1">
                                                        {t('legislation.import_paired_manually')}
                                                    </Badge>
                                                ) : null}
                                            </RegisterCell>
                                        ) : null}
                                        {showReason ? (
                                            <RegisterCell className="text-xs text-ink-muted">
                                                {row.reason ? t(`legislation.import_reason_${row.reason}`) : '—'}
                                            </RegisterCell>
                                        ) : null}
                                        {hasActionsColumn ? (
                                            <RegisterCell align="right" nowrap>
                                                <div className="flex items-center justify-end gap-2">
                                                    {hasPairingColumn && row.line ? (
                                                        <div className="min-w-44 text-left">
                                                            <SimpleSelect
                                                                aria-label={t('legislation.import_pair_pdf')}
                                                                value=""
                                                                placeholder={t('legislation.import_pair_select')}
                                                                disabled={savingLine === row.line}
                                                                onValueChange={(entry) => pairFile(row.line!, entry)}
                                                                items={pairableFiles
                                                                    .filter((file): file is PreviewRow & { entry: string; filename: string } =>
                                                                        Boolean(file.entry && file.filename),
                                                                    )
                                                                    .map((file) => ({
                                                                        value: file.entry,
                                                                        label: file.filename,
                                                                    }))}
                                                            />
                                                        </div>
                                                    ) : null}
                                                    {allowUnpair && row.manually_paired && row.line ? (
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            disabled={savingLine === row.line}
                                                            onClick={() => unpairFile(row.line!)}
                                                        >
                                                            {t('legislation.import_unpair_pdf')}
                                                        </Button>
                                                    ) : null}
                                                    {editable && row.line ? (
                                                        <Button
                                                            type="button"
                                                            variant="secondary"
                                                            size="sm"
                                                            onClick={() =>
                                                                setEditingLine(isEditing ? null : (row.line ?? null))
                                                            }
                                                        >
                                                            <Pencil aria-hidden="true" className="size-3.5" />
                                                            {t('legislation.import_edit_row')}
                                                        </Button>
                                                    ) : null}
                                                </div>
                                            </RegisterCell>
                                        ) : null}
                                    </RegisterRow>
                                );

                                if (!isEditing || !row.line || !updateUrl) {
                                    return [mainRow];
                                }

                                return [
                                    mainRow,
                                    <PreviewRowEditor
                                        key={`${rowKey}-editor`}
                                        kind={kind}
                                        row={row}
                                        colSpan={colSpan}
                                        updateUrl={updateUrl}
                                        authorSuggestions={authorSuggestions}
                                        onClose={() => setEditingLine(null)}
                                    />,
                                ];
                            })
                        )}
                    </RegisterBody>
                </Register>
            </PanelBody>
        </Panel>
    );
}

function PreviewRowEditor({
    kind,
    row,
    colSpan,
    updateUrl,
    authorSuggestions,
    onClose,
}: {
    kind: 'ordinance' | 'resolution';
    row: PreviewRow;
    colSpan: number;
    updateUrl: string;
    authorSuggestions: string[];
    onClose: () => void;
}) {
    const { t } = useTranslations();
    const isOrdinance = kind === 'ordinance';
    const statuses = isOrdinance ? ORDINANCE_STATUSES : RESOLUTION_STATUSES;
    const primaryDateField = isOrdinance ? 'enacted_on' : 'adopted_on';
    const fields = row.fields ?? {};

    const [number, setNumber] = useState(row.number ?? '');
    const [seriesYear, setSeriesYear] = useState(
        String(fields.series_year ?? row.series_year ?? new Date().getFullYear()),
    );
    const [title, setTitle] = useState(fields.title ?? row.title ?? '');
    const [status, setStatus] = useState(fields.status ?? row.status ?? (isOrdinance ? 'enacted' : 'adopted'));
    const [author, setAuthor] = useState(fields.author ?? row.author ?? '');
    const [coAuthors, setCoAuthors] = useState<string[]>(fields.co_authors ?? row.co_authors ?? []);
    const [primaryDate, setPrimaryDate] = useState(
        (isOrdinance ? fields.enacted_on : fields.adopted_on) ?? '',
    );
    const [effectivityDate, setEffectivityDate] = useState(fields.effectivity_date ?? '');
    const [saving, setSaving] = useState(false);

    function save(event: FormEvent) {
        event.preventDefault();

        if (!row.line) {
            return;
        }

        setSaving(true);
        router.patch(
            updateUrl,
            {
                line: row.line,
                fields: {
                    number: number.trim(),
                    series_year: Number(seriesYear),
                    title: title.trim(),
                    status,
                    author: author.trim() || null,
                    co_authors: coAuthors,
                    [primaryDateField]: primaryDate || null,
                    effectivity_date: effectivityDate || null,
                },
            },
            {
                preserveScroll: true,
                onSuccess: () => onClose(),
                onFinish: () => setSaving(false),
            },
        );
    }

    return (
        <RegisterRow className="bg-canvas-sunk/60 hover:bg-canvas-sunk/60">
            <TableCell colSpan={colSpan} className="p-4">
                <form onSubmit={save} className="space-y-3 rounded-md border border-line bg-surface p-4">
                    <div className="grid gap-3 sm:grid-cols-4">
                        <Field id={`edit_${row.line}_number`} label={t('legislation.number')} required>
                            <Input
                                id={`edit_${row.line}_number`}
                                value={number}
                                onChange={(event) => setNumber(event.target.value)}
                                required
                                className="font-mono"
                            />
                        </Field>
                        <Field id={`edit_${row.line}_year`} label={t('legislation.year')} required>
                            <Input
                                id={`edit_${row.line}_year`}
                                type="number"
                                min={1900}
                                max={2100}
                                value={seriesYear}
                                onChange={(event) => setSeriesYear(event.target.value)}
                                required
                            />
                        </Field>
                        <Field id={`edit_${row.line}_status`} label={t('legislation.status')} required>
                            <SimpleSelect
                                id={`edit_${row.line}_status`}
                                value={status}
                                onValueChange={setStatus}
                                items={statuses.map((item) => ({
                                    value: item,
                                    label: t(`legislation.status_${item}`),
                                }))}
                            />
                        </Field>
                        <Field id={`edit_${row.line}_primary_date`} label={t(isOrdinance ? 'legislation.enacted_on' : 'legislation.adopted_on')}>
                            <Input
                                id={`edit_${row.line}_primary_date`}
                                type="date"
                                value={primaryDate}
                                onChange={(event) => setPrimaryDate(event.target.value)}
                            />
                        </Field>
                    </div>

                    <div className="grid gap-3 sm:grid-cols-3">
                        <div className="sm:col-span-2">
                            <Field id={`edit_${row.line}_title`} label={t('legislation.title')} required>
                                <Input
                                    id={`edit_${row.line}_title`}
                                    value={title}
                                    onChange={(event) => setTitle(event.target.value)}
                                    required
                                />
                            </Field>
                        </div>
                        <Field id={`edit_${row.line}_effectivity`} label={t('legislation.effectivity_date')}>
                            <Input
                                id={`edit_${row.line}_effectivity`}
                                type="date"
                                value={effectivityDate}
                                onChange={(event) => setEffectivityDate(event.target.value)}
                            />
                        </Field>
                    </div>

                    <AuthorFields
                        compact
                        idPrefix={`edit_${row.line}`}
                        author={author}
                        coAuthors={coAuthors}
                        suggestions={authorSuggestions}
                        onAuthorChange={setAuthor}
                        onCoAuthorsChange={setCoAuthors}
                    />

                    <div className="flex justify-end gap-2">
                        <Button type="button" variant="ghost" size="sm" onClick={onClose}>
                            {t('legislation.cancel')}
                        </Button>
                        <Button type="submit" variant="primary" size="sm" disabled={saving}>
                            {t('legislation.import_save_row')}
                        </Button>
                    </div>
                </form>
            </TableCell>
        </RegisterRow>
    );
}
