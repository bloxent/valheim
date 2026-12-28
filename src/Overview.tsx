import { Button, Card, CopyOnClick, Switch, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useChange, useRead, type Overview as Data } from './api';
import { Change } from './Changing';
import type { Go } from './Page';
import { Dot, Name, Pending, Quiet } from './ui';
import { ago, exactly, gigabytes, listed, span, useWords } from './words';

export function Overview({ go, open }: { go: Go; open: string[] }) {
    const { t, locale, problem } = useWords();
    const start = useServerPermission('control.start');
    const stop = useServerPermission('control.stop');
    const restarts = useServerPermission('ext.valheim.restart');
    const worlds = useServerPermission('ext.valheim.worlds');
    const files = [useServerPermission('file.create'), useServerPermission('file.update'), useServerPermission('file.delete'), useServerPermission('file.archive')].every(Boolean);
    const query = useRead<Data>('overview', 'overview', { every: 15_000 });
    const [ask, setAsk] = useState(false);
    const [copy, setCopy] = useState(true);
    const power = useChange((api) => api.power('start'));
    const data = query.data;
    if (!data) return <Pending error={query.error} again={query.refetch} />;
    const running = data.state === 'running';
    const { memory } = data;
    const copies = worlds && files && data.reads;
    return (
        <div className='valh-stack'>
            <dl className='valh-facts'>
                <div>
                    <dt>{t('overview.server')}</dt>
                    <dd><Dot tone={running ? (data.ready || data.version === null ? 'good' : 'warn') : data.state === 'offline' ? 'off' : 'warn'} />{t(running && data.version !== null && !data.ready ? 'overview.loading' : `state.${data.state}`)}</dd>
                    <Quiet>{data.name ? <Name>{data.name}</Name> : t('overview.no_name')}</Quiet>
                </div>
                <div>
                    <dt>{t('overview.players')}</dt>
                    <dd>{!running ? '0' : (data.count ?? t('overview.unknown'))}</dd>
                    <Quiet>{data.names.length ? <Name>{listed(data.names.slice(0, 6), locale)}</Name> : !running ? t('overview.off') : data.count === 0 ? t('overview.nobody') : data.count === null ? t('overview.not_said') : ''}</Quiet>
                </div>
                <div>
                    <dt>{t('overview.world')}</dt>
                    <dd><Name>{data.world ?? '?'}</Name></dd>
                    <Quiet>{data.day !== null ? t('overview.day', { count: data.day }) : running ? t('overview.no_day') : ''}</Quiet>
                </div>
                <div>
                    <dt>{t('overview.code')}</dt>
                    <dd>{data.code && running ? <CopyOnClick text={data.code}><button type='button' className='valh-code' dir='ltr'>{data.code}</button></CopyOnClick> : t(data.crossplay ? 'overview.unknown' : 'overview.no_code')}</dd>
                    <Quiet>{t(!data.crossplay ? 'overview.code_off' : data.code && running ? 'overview.code_about' : running ? 'overview.not_said' : 'overview.code_later')}</Quiet>
                </div>
            </dl>

            <Card title={t('overview.now')}>
                <ul className='valh-rows'>
                    {!data.problems.some((one) => one.level === 'bad') && <li className='valh-row'><Dot tone='good' /><div className='valh-grow'>{t('overview.fine')}</div></li>}
                    {data.problems.map((one) => (
                        <li key={one.word} className='valh-row'>
                            <Dot tone={one.level === 'bad' ? 'bad' : 'off'} />
                            <div className='valh-grow'>{t(`checks.${one.word}`, one.about)}</div>
                            {one.to && open.includes(one.to) && <Button isSecondary color='grey' className='valh-text' onClick={() => go(one.to!)}>{t('overview.look')}</Button>}
                        </li>
                    ))}
                    {data.next && <li className='valh-row'><Dot tone='off' /><div className='valh-grow'>{t('overview.next', { time: exactly(data.next, locale) })}</div></li>}
                </ul>
                {!data.reads && <Quiet>{t('overview.no_files')}</Quiet>}
                <div className='valh-row'>
                    {data.state === 'offline' && start && <Button isLoading={power.isPending} onClick={() => power.mutate()}>{t('overview.start')}</Button>}
                    {running && restarts && start && stop && <Button isSecondary color='grey' className='valh-text' onClick={() => setAsk(true)}>{t('overview.restart')}</Button>}
                </div>
                {!!power.error && <p role='alert' className='valh-wrong'>{problem(power.error)}</p>}
            </Card>

            <Card title={t('overview.about')}>
                <dl className='valh-pairs'>
                    {data.address && <div><dt>{t('overview.address')}</dt><dd><CopyOnClick text={data.address}><button type='button' className='valh-link' dir='ltr'>{data.address}</button></CopyOnClick></dd></div>}
                    <div><dt>{t('overview.version')}</dt><dd>{data.version ? <bdi dir='ltr'>{data.version}</bdi> : t('overview.unknown')}</dd></div>
                    <div><dt>{t('set.crossplay')}</dt><dd>{t(data.crossplay ? 'on' : 'off')}</dd></div>
                    <div><dt>{t('set.public')}</dt><dd>{t(data.public ? 'yes' : 'no')}</dd></div>
                    <div><dt>{t('overview.saved')}</dt><dd>{data.saved ? ago(data.saved, locale) : t('overview.unknown')}</dd></div>
                    <div><dt>{t('overview.memory')}</dt><dd><bdi>{gigabytes(running ? memory.now : 0, locale)}</bdi>{memory.limit > 0 && <Quiet>{t('overview.limit', { most: gigabytes(memory.limit, locale) })}</Quiet>}</dd></div>
                    {running && <div><dt>{t('overview.up')}</dt><dd>{span(data.up / 60, locale)}</dd></div>}
                </dl>
                <Quiet>{t('overview.log')}</Quiet>
            </Card>
            <Change open={ask} title={t('overview.restart')} go={t('overview.restart')} state={data.state} run={(api, how) => api.send('post', 'restart', { ...how, copy: copy && copies })} onClose={() => setAsk(false)}>
                <p>{t('restart.about')}</p>
                {data.count !== null && data.count > 0 && <p>{t('restart.on_now', { count: data.count })}</p>}
                {copies && <Switch checked={copy} onChange={setCopy} label={t('plan.copy')} />}
            </Change>
        </div>
    );
}
