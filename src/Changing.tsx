import { Button, toast, useServerPermission } from '@pterodactyl/sdk';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useApi, useChange, useRead, type Api, type Job } from './api';
import { called } from './here';
import { Ask, Dot, Name, Picks, Quiet } from './ui';
import { listed, useWords } from './words';

export type How = { later?: boolean; restart?: boolean };

/** A change that needs the game to be off: with the server running, the person agrees to a restart, or lets it wait for the next start. */
export function Change<T>({ open, title, go, danger, disabled, state, later, other, run, onClose, onDone, children }: {
    open: boolean;
    title: string;
    go: string;
    danger?: boolean;
    disabled?: boolean;
    state: string;
    /** The person may do it without a restart; `other` names what that means here. */
    later?: boolean;
    other?: { label: string; about: string };
    run: (api: Api, how: How) => Promise<T>;
    onClose: () => void;
    onDone?: () => void;
    children?: ReactNode;
}) {
    const { t } = useWords();
    const stop = useServerPermission('control.stop');
    const start = useServerPermission('control.start');
    const power = stop && start;
    const running = state !== 'offline';
    const [how, setHow] = useState<'restart' | 'later'>('restart');
    const way = later && !power ? 'later' : how;
    const waits = running && !!later && way === 'later';
    const send = useChange((api) => run(api, !running ? {} : waits ? { later: true } : { restart: true }), () => {
        toast.success(t(!running ? 'saved' : waits && !other ? 'restart.waits' : 'restart.begun'));
        onDone?.();
        onClose();
    });
    const close = () => {
        send.reset();
        onClose();
    };
    return (
        <Ask open={open} title={title} go={go} danger={danger} pending={send.isPending} error={send.error} disabled={disabled || (running && !power && !later)} onClose={close} onGo={() => send.mutate()}>
            {children}
            {running && !power && !later && <Quiet>{t('restart.no_right')}</Quiet>}
            {running && later && power && <Picks label={t('restart.when')} value={way} onChange={setHow} options={[{ value: 'restart', label: t('restart.now') }, { value: 'later', label: other?.label ?? t('restart.next') }]} />}
            {waits && <Quiet>{other?.about ?? t('restart.next_about')}</Quiet>}
            {running && power && !waits && <p className='valh-wrong'>{t('restart.no_warning')}</p>}
        </Ask>
    );
}

/** What is being done right now, above every tab, and how the last thing ended. */
export function Now() {
    const { t, locale, stopped } = useWords();
    const api = useApi();
    const [away, setAway] = useState<number | null>(null);
    const query = useRead<{ job: Job | null }>('now', 'now', { every: 4000 });
    const job = query.data?.job ?? null;
    const status = job && `${job.id}:${job.status}`;
    const before = useRef(status);
    useEffect(() => {
        // Something ended: what the tabs show is old.
        if (before.current && status !== before.current) void api.renew();
        before.current = status;
    });
    if (!job || job.id === away || (job.status === 'done' && !job.note)) return null;
    const running = job.status === 'running';
    return (
        <div role='status' className='valh-now'>
            <Dot tone={running ? 'warn' : job.status === 'failed' ? 'bad' : 'good'} />
            <div className='valh-grow'>
                <div className='valh-title'>{t(`job.${job.kind}`)}{job.about.name && <span className='valh-tag'><Name>{job.kind === 'settings' ? listed(called(t, job.about.name), locale) : job.about.name}</Name></span>}</div>
                <Quiet>{running ? `${t(`job.step_${job.step}`)}${job.part && ['act', 'fetch'].includes(job.step) ? ` ${t('job.part', { now: job.part[0], all: job.part[1] })}` : ''}` : job.note || job.status === 'failed' ? stopped(job.note ?? 'trouble', job.with) : ''}</Quiet>
            </div>
            {!running && <Button isSecondary color='grey' className='valh-text' onClick={() => setAway(job.id)}>{t('job.close')}</Button>}
        </div>
    );
}
