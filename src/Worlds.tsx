import { Button, Card, Input, Switch, toast, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useChange, useRead, type World, type Worlds as Data } from './api';
import { Arrivals } from './Arrivals';
import { Change } from './Changing';
import { Ask, Line, Name, Pending, Quiet, Row, Small } from './ui';
import { ago, exactly, listed, size, useWords } from './words';

type From = 'copy' | 'auto' | 'world' | 'file';
type Doing =
    | { what: 'copy' | 'choose' | 'drop' | 'rename'; of: string }
    | { what: 'bring'; from: From; id: string; of: string; at?: string }
    | { what: 'forget'; kind: 'copy' | 'file'; id: string; of: string }
    | { what: 'fresh' }
    | { what: 'backups'; of: string };
const NAME = /^[\p{L}\p{N}](?:[\p{L}\p{N} _-]{0,38}[\p{L}\p{N}])?$/u;
const SEED = /^[A-Za-z0-9]{1,10}$/;
const seed = () => Array.from(crypto.getRandomValues(new Uint8Array(10)), (one) => 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'[one % 55]).join('');

export function Worlds() {
    const { t, locale, problem } = useWords();
    const updates = useServerPermission('file.update');
    const creates = useServerPermission('file.create');
    const all = [updates, creates, useServerPermission('file.delete'), useServerPermission('file.archive')].every(Boolean);
    const startup = useServerPermission('startup.update');
    const query = useRead<Data>('worlds', 'worlds');
    const [doing, setDoing] = useState<Doing | null>(null);
    const [name, setName] = useState('');
    const [seeded, setSeeded] = useState(true);
    const [grain, setGrain] = useState(seed);
    const link = useChange<{ url: string }, string>((api, copy) => api.get('worlds/link', { copy }), (data) => { location.href = data.url; });
    const done = () => setDoing(null);
    const drop = useChange((api) => (doing!.what === 'drop' ? api.send('post', 'worlds/drop', { of: doing!.of }) : api.send('post', 'worlds/forget', doing!.what === 'forget' ? { what: doing!.kind, id: doing!.id } : {})), () => { toast.success(t('worlds.gone')); done(); });
    const data = query.data;
    if (!data) return <Pending error={query.error} again={query.refetch} />;
    const there = (of: string) => data.worlds.find((one) => one.name === of && one.there);
    // Without knowing which one the game has open it may be any of them.
    const open = (of: string) => data.state !== 'offline' && (!data.sure || (there(of)?.open ?? (of === data.now)));
    const chooses = data.chooses && startup;
    const begin = (next: Doing) => {
        if (next.what === 'bring') setName(next.from === 'world' ? '' : next.of);
        if (next.what === 'rename') setName(next.of);
        if (next.what === 'fresh') { setName(''); setGrain(seed()); }
        drop.reset();
        setDoing(next);
    };
    const removes = doing?.what === 'drop' || doing?.what === 'forget';
    const asks = doing && !removes && doing.what !== 'backups' ? doing : null;
    const replaces = asks?.what === 'bring' && !!there(name);
    const restarts = asks && (asks.what === 'choose' || asks.what === 'fresh' || (asks.what === 'bring' ? replaces && open(name) : open(asks.of)));
    const named = NAME.test(name);
    const taken = data.worlds.some((one) => one.there && one.name.toLowerCase() === name.toLowerCase());
    const ready = !asks || asks.what === 'copy' || asks.what === 'choose' || (asks.what === 'bring' ? (named || replaces) && !(asks.from === 'world' && name === asks.id) : named && !taken && (asks.what !== 'fresh' || !seeded || SEED.test(grain)));
    const about = (one: World) => listed([...(one.size !== null ? [size(one.size, locale)] : []), ...(one.changed ? [t('worlds.saved', { time: ago(one.changed, locale) })] : []), ...(one.seed ? [t('worlds.has_seed', { name: one.seed })] : [])], locale);
    const of = doing?.what === 'backups' ? data.worlds.find((one) => one.name === doing.of) : undefined;
    return (
        <div className='valh-stack'>
            <Card title={t('worlds.title')}>
                <Quiet>{t('worlds.about')}</Quiet>
                {!there(data.now) && <Quiet>{t('worlds.coming', { name: data.now })}</Quiet>}
                {data.worlds.length === 0 ? <Quiet>{t('worlds.none')}</Quiet> : (
                    <ul className='valh-rows'>
                        {data.worlds.map((one) => (
                            <Row key={one.name} tone={one.used ? 'good' : 'off'} title={<><Name>{one.name}</Name>{one.used && <span className='valh-tag'>{t('worlds.used')}</span>}{!one.there && <span className='valh-tag'>{t('worlds.only_backups')}</span>}</>} about={<>{about(one)}{!one.whole && <><br />{t('worlds.half')}</>}{one.open && data.state !== 'offline' && !one.used && <><br />{t('worlds.maybe_open')}</>}</>}>
                                {one.there && !one.used && chooses && <Small onClick={() => begin({ what: 'choose', of: one.name })}>{t('worlds.choose')}</Small>}
                                {one.there && all && <Small onClick={() => begin({ what: 'copy', of: one.name })}>{t('worlds.copy')}</Small>}
                                {one.there && all && <Small onClick={() => begin({ what: 'bring', from: 'world', id: one.name, of: one.name })}>{t('worlds.double')}</Small>}
                                {one.there && updates && creates && (!one.used || chooses) && <Small onClick={() => begin({ what: 'rename', of: one.name })}>{t('worlds.rename')}</Small>}
                                {one.backups.length > 0 && <Small onClick={() => begin({ what: 'backups', of: one.name })}>{t('worlds.backups', { count: one.backups.length })}</Small>}
                                {one.there && all && !open(one.name) && <Small onClick={() => begin({ what: 'drop', of: one.name })}>{t('delete')}</Small>}
                            </Row>
                        ))}
                    </ul>
                )}
                {chooses && updates && creates && <Button isSecondary color='grey' className='valh-text' onClick={() => begin({ what: 'fresh' })}>{t('worlds.fresh')}</Button>}
            </Card>

            <Card title={t('worlds.copies')}>
                <Quiet>{t('worlds.copies_about')}{data.most > 0 && ` ${t('worlds.most', { count: data.most })}`}</Quiet>
                {data.copies.length === 0 ? <Quiet>{t('worlds.copies_none')}</Quiet> : (
                    <ul className='valh-rows'>
                        {data.copies.map((one) => (
                            <Row key={one.id} title={<><Name>{one.of}</Name><span className='valh-tag'>{exactly(one.at, locale)}</span></>} about={listed([t(`worlds.why_${one.why}`), size(one.size, locale), ...(one.by ? [one.by] : [])], locale)}>
                                {all && <Small onClick={() => begin({ what: 'bring', from: 'copy', id: one.id, of: one.of, at: one.at })}>{t('worlds.bring')}</Small>}
                                {one.packed && <Small disabled={link.isPending} onClick={() => link.mutate(one.id)}>{t('worlds.download')}</Small>}
                                {all && <Small onClick={() => begin({ what: 'forget', kind: 'copy', id: one.id, of: one.of })}>{t('delete')}</Small>}
                            </Row>
                        ))}
                    </ul>
                )}
                {!!link.error && <p role='alert' className='valh-wrong'>{problem(link.error)}</p>}
            </Card>

            {all && (
                <Card title={t('worlds.arrivals')}>
                    <Quiet>{t('worlds.arrivals_about')}</Quiet>
                    <Arrivals what='worlds' list={data.arrivals} folder={data.folder}>
                        {(one) => (
                            <>
                                {one.kind !== 'half' && <Small onClick={() => begin({ what: 'bring', from: 'file', id: one.name, of: one.name.replace(/\.zip$/i, '') })}>{t('worlds.take')}</Small>}
                                <Small onClick={() => begin({ what: 'forget', kind: 'file', id: one.name, of: one.name })}>{t('delete')}</Small>
                            </>
                        )}
                    </Arrivals>
                </Card>
            )}

            <Change
                open={asks !== null}
                title={asks ? t(`worlds.${asks.what}_ask`, { name: 'of' in asks ? asks.of : '' }) : ''}
                go={asks ? t(asks.what !== 'bring' ? `worlds.${asks.what}` : asks.from === 'world' ? 'worlds.double' : asks.from === 'file' ? 'worlds.take' : 'worlds.bring') : ''}
                // What the game does not have open needs no restart.
                state={restarts ? data.state : 'offline'}
                disabled={!ready}
                later={asks?.what === 'copy'}
                other={asks?.what === 'copy' ? { label: t('worlds.running'), about: t('worlds.running_about') } : undefined}
                run={(api, how) =>
                    asks!.what === 'bring' ? api.send('post', 'worlds/bring', { ...how, from: asks!.from, id: asks!.id, as: name, replace: replaces })
                    : asks!.what === 'fresh' ? api.send('post', 'worlds/fresh', { ...how, name, seed: seeded ? grain : null })
                    : asks!.what === 'choose' ? api.send('post', 'worlds/choose', { ...how, name: asks!.of })
                    : api.send('post', `worlds/${asks!.what}`, { ...how, of: asks!.of, as: name })}
                onClose={done}
            >
                {asks && <p>{t(asks.what === 'bring' ? `worlds.from_${asks.from}` : `worlds.${asks.what}_about`, { time: 'at' in asks && asks.at ? exactly(asks.at, locale) : '' })}</p>}
                {asks && (asks.what === 'bring' || asks.what === 'rename' || asks.what === 'fresh') && (
                    <Line id='valh-world' label={t('worlds.name')} help={t('worlds.name_about')}><Input id='valh-world' dir='auto' maxLength={100} value={name} onChange={(event) => setName(event.target.value)} /></Line>
                )}
                {asks?.what === 'bring' && (replaces ? <p className='valh-wrong'>{t('worlds.replaces')}</p> : name && <Quiet>{t('worlds.beside')}</Quiet>)}
                {asks && (asks.what === 'rename' || asks.what === 'fresh') && taken && name !== ('of' in asks ? asks.of : '') && <p className='valh-wrong'>{t('stops.there', { name })}</p>}
                {asks?.what === 'fresh' && (
                    <>
                        <Switch checked={seeded} onChange={setSeeded} label={t('worlds.seeded')} />
                        {seeded && <Line id='valh-seed' label={t('worlds.seed')} help={t('worlds.seed_about')}><Input id='valh-seed' dir='ltr' maxLength={10} value={grain} onChange={(event) => setGrain(event.target.value)} /></Line>}
                    </>
                )}
            </Change>
            <Ask open={doing?.what === 'backups'} title={t('worlds.backups_title', { name: of?.name ?? '' })} go={t('job.close')} onClose={done} onGo={done}>
                <Quiet>{t('worlds.backups_about')}</Quiet>
                <ul className='valh-list valh-scroll'>
                    {of?.backups.map((one) => (
                        <li key={one.id}>
                            <span>{exactly(one.at, locale)}</span>
                            {one.size !== null && <span className='valh-tag'>{size(one.size, locale)}</span>}
                            {all && <Small onClick={() => begin({ what: 'bring', from: 'auto', id: one.id, of: of.name, at: one.at })}>{t('worlds.bring')}</Small>}
                            {all && <Small onClick={() => begin({ what: 'drop', of: one.id })}>{t('delete')}</Small>}
                        </li>
                    ))}
                </ul>
            </Ask>
            <Ask open={removes} danger={doing?.what === 'forget'} title={doing && removes ? t(`worlds.${doing.what}_ask`, { name: 'of' in doing ? doing.of : '' }) : ''} go={t('delete')} pending={drop.isPending} error={drop.error} onClose={done} onGo={() => drop.mutate()}>
                <p>{doing && removes ? t(`worlds.${doing.what}_about`) : ''}</p>
                {doing?.what === 'drop' && doing.of === data.now && <p className='valh-wrong'>{t('worlds.drop_used')}</p>}
            </Ask>
        </div>
    );
}
