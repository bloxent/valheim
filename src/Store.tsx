import { Button, Card, Input, Select, Spinner } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useRead, type Found, type Install as Plan, type Mod } from './api';
import { Change } from './Changing';
import { Name, Picks, Quiet, Row, Small } from './ui';
import { ago, listed, useWords } from './words';

export type Which = { owner: string; name: string };
const plain = (name: string) => name.replaceAll('_', ' ');

/** Mods at Thunderstore. */
export function Store({ mods, onTake }: { mods: Mod[]; onTake: (one: Which) => void }) {
    const { t, locale, problem } = useWords();
    const [typed, setTyped] = useState('');
    const [words, setWords] = useState('');
    const [order, setOrder] = useState<'popular' | 'updated' | 'new'>('popular');
    const [page, setPage] = useState(1);
    const [shown, setShown] = useState(false);
    const query = useRead<{ count: number; results: Found[]; more: boolean }>('store', 'store', { params: { words, page, order }, enabled: shown, stale: 600_000 });
    const here = new Set(mods.map((one) => one.folder));
    return (
        <Card title={t('store.title')}>
            <Quiet>{t('store.about')}</Quiet>
            <form className='valh-bar' onSubmit={(event) => { event.preventDefault(); setWords(typed.trim()); setPage(1); setShown(true); }}>
                <Input type='search' aria-label={t('store.search')} placeholder={t('store.search')} maxLength={80} value={typed} onChange={(event) => setTyped(event.target.value)} />
                <Button type='submit' isSecondary color='grey' className='valh-text'>{t(typed.trim() || shown ? 'store.find' : 'store.look')}</Button>
            </form>
            {shown && <Picks label={t('store.order')} value={order} onChange={(next) => { setOrder(next); setPage(1); }} options={(['popular', 'updated', 'new'] as const).map((one) => ({ value: one, label: t(`store.${one}`) }))} />}
            {query.isFetching && !query.data && <div className='valh-waiting'><Spinner /></div>}
            {!!query.error && <p role='alert' className='valh-wrong'>{problem(query.error)}</p>}
            {query.data && (query.data.results.length === 0 ? <Quiet>{t('store.none')}</Quiet> : (
                <ul className='valh-rows'>
                    {query.data.results.map((one) => (
                        <Row key={`${one.owner}-${one.name}`} title={<><Name>{plain(one.name)}</Name>{here.has(`${one.owner}-${one.name}`) && <span className='valh-tag'>{t('store.here')}</span>}{one.old && <span className='valh-tag'>{t('mods.old')}</span>}</>} about={<><Name>{one.about}</Name><br />{listed([one.owner, t('store.downloads', { count: new Intl.NumberFormat(locale, { notation: 'compact' }).format(one.downloads) }), ...(one.updated ? [t('store.changed', { time: ago(one.updated, locale) })] : []), ...(one.sides ? [t(`sides.${one.sides}`)] : [])], locale)}</>}>
                            <Small onClick={() => onTake(one)}>{t('store.take')}</Small>
                        </Row>
                    ))}
                </ul>
            ))}
            {query.data && (page > 1 || query.data.more) && (
                <div className='valh-row'>
                    <Small disabled={page === 1} onClick={() => setPage(page - 1)}>{t('store.before')}</Small>
                    <Small disabled={!query.data.more} onClick={() => setPage(page + 1)}>{t('store.next')}</Small>
                </div>
            )}
        </Card>
    );
}

/** What an installation brings, before it is begun. */
export function Take({ which, state, onClose }: { which: Which | null; state: string; onClose: () => void }) {
    const { t, locale, problem } = useWords();
    const [version, setVersion] = useState('');
    const query = useRead<Plan>('store', 'store/plan', { params: { ...which, ...(version ? { version } : {}) }, enabled: which !== null, stale: 60_000 });
    const data = query.data;
    const brings = data?.items.filter((one) => one.act !== 'stays') ?? [];
    const stays = data?.items.filter((one) => one.act === 'stays') ?? [];
    const close = () => { setVersion(''); onClose(); };
    return (
        <Change open={which !== null} title={t('store.take_ask', { name: plain(which?.name ?? '') })} go={t('store.take')} disabled={!data || brings.length === 0} state={brings.some((one) => one.act === 'update') ? state : 'offline'} run={(api, how) => api.send('post', 'mods/install', { ...how, ...which && { owner: which.owner, name: which.name }, version: version || data!.about.version })} onClose={close}>
            {!data ? (query.error ? <p role='alert' className='valh-wrong'>{problem(query.error)}</p> : <div className='valh-waiting'><Spinner /></div>) : (
                <>
                    <p><Name>{data.about.about}</Name></p>
                    <p><a className='valh-link' href={data.about.page} target='_blank' rel='noreferrer noopener'>{t('store.page')}</a></p>
                    {data.about.old && <p className='valh-wrong'>{t('store.old')}</p>}
                    {data.versions.length > 1 && (
                        <div className='valh-line'>
                            <label htmlFor='valh-version'>{t('overview.version')}</label>
                            <Select id='valh-version' value={version || data.about.version} onChange={(next) => setVersion(String(next))} options={data.versions.map((one) => ({ value: one.version, label: one.version }))} />
                        </div>
                    )}
                    <Quiet>{t('store.brings')}</Quiet>
                    <ul className='valh-list valh-scroll'>
                        {brings.map((one) => (
                            <li key={`${one.owner}-${one.name}`}>
                                <span><bdi>{plain(one.name)}</bdi></span>
                                <strong><bdi dir='ltr'>{one.version}</bdi></strong>
                                <span className='valh-was'>{one.act === 'update' ? t('store.instead', { name: one.now ?? '?' }) : t('store.fresh')}{one.old && ` ${t('mods.old')}`}</span>
                            </li>
                        ))}
                    </ul>
                    {stays.length > 0 && <Quiet>{t('store.stays', { name: listed(stays.map((one) => plain(one.name)), locale) })}</Quiet>}
                    <Quiet>{t(`sides.about_${data.about.sides ?? 'unknown'}`)}</Quiet>
                </>
            )}
        </Change>
    );
}
