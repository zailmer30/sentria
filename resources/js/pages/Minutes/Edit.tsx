import {
    type DiscussionSummaryMeta,
    MinutesTranscriptPanel,
    type MinutesTranscriptAgendaItem,
    type MinutesTranscriptData,
    type SpeakerOptions,
} from '@/components/minutes/MinutesTranscriptPanel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field } from '@/components/ui/field';
import { Textarea } from '@/components/ui/input';
import { PageHeader } from '@/components/ui/page-header';
import { Panel, PanelBody, PanelFoot, PanelHead, PanelSection, PanelTitle } from '@/components/ui/panel';
import { Provenance, ProvenanceField } from '@/components/ui/provenance';
import AppLayout from '@/layouts/AppLayout';
import { useTranslations } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Link, router, useForm } from '@inertiajs/react';
import { AudioLines, PanelRightClose, PanelRightOpen } from 'lucide-react';
import { FormEvent, useState } from 'react';

type MinutesDetail = {
    id: string;
    content: string | null;
    ai_metadata?: {
        discussion_summaries?: Record<string, DiscussionSummaryMeta>;
    };
    session: { id: string; title: string; session_number: string } | null;
};

type Props = {
    minutes: MinutesDetail;
    can?: Record<string, boolean>;
    transcript?: MinutesTranscriptData | null;
    agenda_items?: MinutesTranscriptAgendaItem[];
    segment_agenda_map?: Record<number, string | null>;
    agenda_edit_timestamps?: Record<string, string>;
    speaker_options?: SpeakerOptions;
};

export default function MinutesEdit({
    minutes,
    can = {},
    transcript = null,
    agenda_items = [],
    segment_agenda_map = {},
    agenda_edit_timestamps = {},
    speaker_options = { members: [], guests: [] },
}: Props) {
    const { t } = useTranslations();
    const form = useForm({ content: minutes.content ?? '' });
    const [showTranscript, setShowTranscript] = useState(false);
    const [regeneratingAgendaId, setRegeneratingAgendaId] = useState<string | null>(null);
    const transcriptCount = transcript?.segments.length ?? 0;

    function submit(event: FormEvent) {
        event.preventDefault();
        form.put(`/minutes/${minutes.id}`);
    }

    function regenerateAgendaSummary(agendaItemId: string) {
        router.post(
            `/minutes/${minutes.id}/agenda/${agendaItemId}/regenerate-summary`,
            {},
            {
                preserveScroll: true,
                onStart: () => setRegeneratingAgendaId(agendaItemId),
                onSuccess: (page) => {
                    const nextMinutes = (page.props as { minutes?: MinutesDetail }).minutes;
                    if (nextMinutes && typeof nextMinutes.content === 'string') {
                        form.setData('content', nextMinutes.content);
                    }
                },
                onFinish: () => setRegeneratingAgendaId(null),
            },
        );
    }

    return (
        <AppLayout title={t('minutes.edit')}>
            <div className={cn('mx-auto flex flex-col gap-5', showTranscript ? 'max-w-7xl' : 'max-w-3xl')}>
                <PageHeader
                    title={t('minutes.edit')}
                    description={t('minutes.edit_subtitle')}
                    provenance={
                        minutes.session?.session_number ? (
                            <Provenance bare>
                                <ProvenanceField label={t('minutes.session')}>
                                    {minutes.session.session_number}
                                </ProvenanceField>
                            </Provenance>
                        ) : undefined
                    }
                    actions={
                        can.viewTranscript && minutes.session ? (
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                onClick={() => setShowTranscript((current) => !current)}
                            >
                                {showTranscript ? (
                                    <PanelRightClose aria-hidden="true" strokeWidth={1.75} />
                                ) : (
                                    <PanelRightOpen aria-hidden="true" strokeWidth={1.75} />
                                )}
                                {showTranscript
                                    ? t('minutes.hide_transcript_panel')
                                    : t('minutes.show_transcript_panel')}
                                {transcriptCount > 0 ? (
                                    <Badge variant="secondary" className="tabular">
                                        {transcriptCount}
                                    </Badge>
                                ) : null}
                            </Button>
                        ) : undefined
                    }
                />

                <div
                    className={cn(
                        'grid items-start gap-5',
                        showTranscript ? 'lg:grid-cols-[minmax(0,1fr)_minmax(380px,460px)]' : 'grid-cols-1',
                    )}
                >
                    <Panel>
                        <form onSubmit={submit}>
                            <PanelSection className="space-y-4">
                                <h2 className="text-sm font-semibold text-ink">{t('minutes.form_record')}</h2>
                                <Field
                                    id="content"
                                    label={t('minutes.content')}
                                    hint={t('minutes.content_hint')}
                                    error={form.errors.content}
                                >
                                    <Textarea
                                        id="content"
                                        value={form.data.content}
                                        onChange={(event) => form.setData('content', event.target.value)}
                                        className="min-h-[420px]"
                                        aria-invalid={Boolean(form.errors.content)}
                                    />
                                </Field>
                            </PanelSection>

                            <PanelFoot>
                                <Button type="submit" variant="primary" disabled={form.processing}>
                                    {form.processing ? t('minutes.saving') : t('minutes.save')}
                                </Button>
                                <Button variant="ghost" asChild>
                                    <Link href={`/minutes/${minutes.id}`}>{t('minutes.cancel')}</Link>
                                </Button>
                            </PanelFoot>
                        </form>
                    </Panel>

                    {showTranscript && can.viewTranscript && minutes.session ? (
                        <Panel className="lg:sticky lg:top-6">
                            <PanelHead sunk>
                                <div className="flex items-center gap-2">
                                    <AudioLines aria-hidden="true" className="size-4 text-ink-muted" strokeWidth={1.75} />
                                    <PanelTitle>{t('minutes.tab_transcript')}</PanelTitle>
                                    {transcriptCount > 0 ? (
                                        <Badge variant="secondary" className="tabular">
                                            {transcriptCount}
                                        </Badge>
                                    ) : null}
                                </div>
                            </PanelHead>
                            <PanelBody className="p-0">
                                <MinutesTranscriptPanel
                                    sessionId={minutes.session.id}
                                    transcript={transcript}
                                    agendaItems={agenda_items}
                                    segmentAgendaMap={segment_agenda_map}
                                    agendaEditTimestamps={agenda_edit_timestamps}
                                    discussionSummaries={minutes.ai_metadata?.discussion_summaries ?? {}}
                                    speakerOptions={speaker_options}
                                    canCorrect={Boolean(can.correctTranscript)}
                                    canRegenerateSummary={Boolean(can.regenerateAgendaSummary)}
                                    regeneratingAgendaId={regeneratingAgendaId}
                                    onRegenerateAgendaSummary={regenerateAgendaSummary}
                                    compact
                                />
                            </PanelBody>
                        </Panel>
                    ) : null}
                </div>
            </div>
        </AppLayout>
    );
}
