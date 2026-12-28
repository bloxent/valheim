import { Button, Card, Input, Select, Switch, toast, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useChange, useRead, type Plan as Data } from './api';
import { mark } from './mark';
import { Line, Pending, Quiet, Row, Small } from './ui';
import { ago, exactly, listed, span, useWords } from './words';

const WAITS = [0, 30, 60, 120];

export function Plan() {
    const query = useRead<Data>('plan', 'plan', { every: 60_000 });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={query.refetch} />;
    return (
        <div className='valh-stack'>
            <Restarts key={JSON.stringify(data.restart)} data={data} />
            <Done data={data} />
        </div>
    );
}

function Restarts({ data }: { data: Data }) {
    const { t, locale, dir, problem, stopped } = useWords();
    const power = [useServerPermission('control.start'), useServerPermission('control.stop')].every(Boolean);
    const copies = [useServerPermission('ext.valheim.worlds'), ...['file.read', 'file.read-content', 'file.create', 'file.update', 'file.delete', 'file.archive'].map((one) => useServerPermission(one))].every(Boolean);
    const old = data.restart;
    const [on, setOn] = useState(old?.on ?? false);
    const [times, setTimes] = useState(old?.times.length ? old.times : ['05:00']);
    const [days, setDays] = useState(old?.days.length ? old.days : [1, 2, 3, 4, 5, 6, 7]);
    const [copy, setCopy] = useState(old?.copy ?? copies);
    const [wait, setWait] = useState(old?.wait ?? 60);
    const mine = Intl.DateTimeFormat().resolvedOptions().timeZone;
    // Somebody elsewhere set it: their times stay in their zone.
    const zone = old?.on && old.zone ? old.zone : mine;
    const save = useChange((api) => api.send('put', 'plan/restart', { on, times: [...new Set(times.filter(Boolean))], days, zone, copy: copy && copies, wait }), () => toast.success(t('saved')));
    // The first of January 2024 was a Monday.
    const weekday = (n: number) => new Intl.DateTimeFormat(locale, { weekday: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2024, 0, n)));
    return (
        <Card title={t('plan.title')}>
            <Quiet>{t('plan.about')}</Quiet>
            {data.note && <p role='alert' className='valh-wrong'>{t('plan.missed')} {stopped(data.note)}</p>}
            {data.next && <p>{t('overview.next', { time: exactly(data.next, locale) })}</p>}
            {!power && <Quiet>{t('restart.no_right')}</Quiet>}
            <div ref={mark} dir={dir} className='valh-ask'>
                <Switch checked={on} disabled={!power} onChange={setOn} label={t('plan.on')} />
                {on && (
                    <>
                        <div className='valh-line'>
                            <span className='valh-title'>{t('plan.times')}</span>
                            <div className='valh-row'>
                                {times.map((time, n) => (
                                    <span key={n} className='valh-time'>
                                        <Input type='time' dir='ltr' aria-label={t('plan.time')} value={time} onChange={(event) => setTimes(times.map((one, at) => (at === n ? event.target.value : one)))} />
                                        {times.length > 1 && <Small onClick={() => setTimes(times.filter((_, at) => at !== n))}>{t('plan.remove')}</Small>}
                                    </span>
                                ))}
                                {times.length < 12 && <Small onClick={() => setTimes([...times, '17:00'])}>{t('plan.add')}</Small>}
                            </div>
                            <Quiet>{t('plan.zone', { zone })}</Quiet>
                        </div>
                        <div className='valh-picks' role='group' aria-label={t('plan.days')}>
                            {[1, 2, 3, 4, 5, 6, 7].map((n) => <button key={n} type='button' aria-pressed={days.includes(n)} onClick={() => setDays(days.includes(n) ? days.filter((one) => one !== n) : [...days, n])}>{weekday(n)}</button>)}
                        </div>
                        <Line id='valh-wait' label={t('plan.wait')} help={t('plan.wait_about')}>
                            <Select id='valh-wait' value={String(wait)} onChange={(next) => setWait(Number(next))} options={WAITS.map((one) => ({ value: String(one), label: one ? t('plan.up_to', { time: span(one, locale) }) : t('plan.no_wait') }))} />
                        </Line>
                        {copies && <Switch checked={copy} onChange={setCopy} label={t('plan.copy')} />}
                    </>
                )}
                {(on || old?.on) && <Button disabled={!power || (on && (days.length === 0 || times.every((one) => !one)))} isLoading={save.isPending} onClick={() => save.mutate()}>{t('save')}</Button>}
                {!!save.error && <p role='alert' className='valh-wrong'>{problem(save.error)}</p>}
            </div>
        </Card>
    );
}

function Done({ data }: { data: Data }) {
    const { t, locale, stopped } = useWords();
    if (data.done.length === 0) return null;
    return (
        <Card title={t('done.title')}>
            <ul className='valh-rows'>
                {data.done.map((job) => <Row key={job.id} tone={job.status === 'done' ? 'good' : 'bad'} title={t(`job.${job.kind}`)} about={<>{listed([ago(job.at, locale), t(`done.${job.status}`)], locale)}{job.note && <><br />{stopped(job.note, job.with)}</>}</>} />)}
            </ul>
        </Card>
    );
}
