import { Button, Card, Input, Switch, toast, useServerPermission } from '@pterodactyl/sdk';
import { useState } from 'react';
import { useChange, useRead, type List, type People } from './api';
import { Ask, Line, Name, Pending, Picks, Quiet, Row, Small } from './ui';
import { ago, listed, useWords } from './words';

const LISTS: List[] = ['admin', 'banned', 'permitted'];
const ID = /^(?:[A-Za-z][A-Za-z0-9]{0,15}_[0-9A-Za-z]{3,64}|\d{17})$/;
const bare = (id: string) => id.replace(/^Steam_/, '');
type Doing = { list: List; act: 'add' | 'drop'; id: string; name: string };

export function Players() {
    const { t, locale, problem } = useWords();
    const admins = useServerPermission('ext.valheim.admins');
    const writes = [useServerPermission('file.create'), useServerPermission('file.update')].every(Boolean);
    const query = useRead<People>('players', 'players', { every: 20_000 });
    const [list, setList] = useState<List>('admin');
    const [doing, setDoing] = useState<Doing | null>(null);
    const [typed, setTyped] = useState('');
    const [called, setCalled] = useState('');
    const [search, setSearch] = useState('');
    const [undo, setUndo] = useState(false);
    const [forget, setForget] = useState(false);
    const act = useChange((api) => api.send<{ changed: boolean }>('post', 'players', doing!), (data) => {
        toast.success(t(data.changed ? 'saved' : 'players.already'));
        setDoing(null);
        setTyped('');
        setCalled('');
    });
    const back = useChange((api) => api.send('post', 'players/undo', { list, id: here!.before[0]!.id, mark: here!.mark }), () => { toast.success(t('saved')); setUndo(false); });
    const keep = useChange<unknown, boolean>((api, on) => api.send('put', 'players/keep', { on }), () => toast.success(t('saved')));
    const clear = useChange((api) => api.send('post', 'players/forget'), () => { toast.success(t('players.forgotten')); setForget(false); });
    const data = query.data;
    const here = data?.lists[list];
    if (!data) return <Pending error={query.error} again={query.refetch} />;
    const running = data.state === 'running';
    const may = (which: List) => writes && data.reads && (which !== 'admin' || admins);
    const names = new Map(data.people.map((one) => [bare(one.id), one.name]));
    const inside = (which: List, id: string) => data.lists[which]?.ids.some((one) => bare(one) === bare(id)) ?? false;
    const ask = (next: Doing) => { act.reset(); setDoing(next); };
    const id = /^\d{17}$/.test(typed.trim()) ? `Steam_${typed.trim()}` : typed.trim();
    const wanted = search.trim().toLocaleLowerCase();
    const on = new Set(data.on.map((one) => one.id));
    const known = data.people.filter((one) => !on.has(one.id) && (!wanted || `${one.name} ${one.id}`.toLocaleLowerCase().includes(wanted)));
    const tags = (one: string) => LISTS.filter((which) => inside(which, one)).map((which) => <span key={which} className='valh-tag'>{t(`players.is_${which}`)}</span>);
    const buttons = (one: string, name: string) => LISTS.filter((which) => may(which) && !inside(which, one)).map((which) => <Small key={which} onClick={() => ask({ list: which, act: 'add', id: one, name })}>{t(`players.add_${which}`)}</Small>);
    return (
        <div className='valh-stack'>
            <Card title={t('players.here')}>
                {!running ? <Quiet>{t('overview.off')}</Quiet> : data.on.length === 0 ? <Quiet>{t(data.count === 0 ? 'overview.nobody' : 'overview.not_said')}</Quiet> : (
                    <ul className='valh-rows'>
                        {data.on.map((one) => (
                            <Row key={one.name} tone='good' title={<><Name>{one.name}</Name>{one.id && tags(one.id)}</>} about={<>{t('players.since', { time: ago(one.since, locale) })}<br />{one.id ? <bdi dir='ltr'>{one.id}</bdi> : t('players.no_id')}</>}>
                                {one.id && buttons(one.id, one.name)}
                            </Row>
                        ))}
                    </ul>
                )}
                {running && data.count !== null && data.count > data.on.length && <Quiet>{t('players.more', { count: data.count - data.on.length })}</Quiet>}
                <Quiet>{t('players.no_console')}</Quiet>
                {data.loader && <Quiet>{t('players.with_mods')}</Quiet>}
            </Card>

            <Card title={t('players.lists')}>
                {!data.reads ? <Quiet>{t('overview.no_files')}</Quiet> : (
                    <>
                        <Picks label={t('players.lists')} value={list} onChange={setList} options={LISTS.map((one) => ({ value: one, label: `${t(`players.list_${one}`)} (${data.lists[one]?.ids.length ?? 0})` }))} />
                        <Quiet>{t(`players.about_${list}`)}</Quiet>
                        {!here?.ids.length ? <Quiet>{t(`players.none_${list}`)}</Quiet> : (
                            <ul className='valh-rows'>
                                {here.ids.map((one) => (
                                    <Row key={one} title={names.has(bare(one)) ? <Name>{names.get(bare(one))}</Name> : <bdi dir='ltr'>{one}</bdi>} about={names.has(bare(one)) ? <bdi dir='ltr'>{one}</bdi> : t('players.unseen')}>
                                        {may(list) && <Small onClick={() => ask({ list, act: 'drop', id: one, name: names.get(bare(one)) ?? '' })}>{t('players.take_off')}</Small>}
                                    </Row>
                                ))}
                            </ul>
                        )}
                        {may(list) ? (
                            <form className='valh-two' onSubmit={(event) => { event.preventDefault(); if (ID.test(id)) ask({ list, act: 'add', id, name: called.trim() || names.get(bare(id)) || '' }); }}>
                                <Line id='valh-id' label={t('players.id')} help={t('players.id_about')}><Input id='valh-id' dir='ltr' maxLength={90} placeholder='Steam_76561198…' value={typed} onChange={(event) => setTyped(event.target.value)} /></Line>
                                <Line id='valh-called' label={t('players.name')} help={t('players.name_about')}><Input id='valh-called' dir='auto' maxLength={60} value={called} onChange={(event) => setCalled(event.target.value)} /></Line>
                                <Button type='submit' isSecondary color='grey' className='valh-text' disabled={!ID.test(id)}>{t(`players.add_${list}`)}</Button>
                            </form>
                        ) : <Quiet>{t(list === 'admin' && !admins ? 'players.no_admins' : 'players.no_right')}</Quiet>}
                        {may(list) && !!here?.before.length && <Small onClick={() => { back.reset(); setUndo(true); }}>{t('players.undo')}</Small>}
                    </>
                )}
            </Card>

            <Card title={t('players.known')}>
                <Quiet>{t('players.known_about')}</Quiet>
                <Switch checked={data.keeps} disabled={keep.isPending} onChange={(next) => keep.mutate(next)} label={t('players.keep')} />
                <Quiet className='valh-after'>{t('players.keep_about')}</Quiet>
                {!!keep.error && <p role='alert' className='valh-wrong'>{problem(keep.error)}</p>}
                {data.people.length > 8 && <Input type='search' aria-label={t('players.search')} placeholder={t('players.search')} value={search} onChange={(event) => setSearch(event.target.value)} />}
                {known.length === 0 ? <Quiet>{t(wanted ? 'players.no_match' : 'players.known_none')}</Quiet> : (
                    <ul className='valh-rows'>
                        {known.slice(0, 50).map((one) => (
                            <Row key={one.id} title={<><Name>{one.name}</Name>{tags(one.id)}</>} about={<><bdi dir='ltr'>{one.id}</bdi>{one.last && <><br />{t('players.last', { time: ago(one.last, locale) })}</>}</>}>{buttons(one.id, one.name)}</Row>
                        ))}
                    </ul>
                )}
                {data.people.length > 0 && <Small onClick={() => { clear.reset(); setForget(true); }}>{t('players.forget')}</Small>}
            </Card>

            {data.refused.length > 0 && (
                <Card title={t('players.refused')}>
                    <Quiet>{t('players.refused_about')}</Quiet>
                    <ul className='valh-rows'>
                        {data.refused.slice(0, 10).map((one, n) => <Row key={n} title={t(`refused.${one.why}`)} about={listed([...(one.id ? [names.get(bare(one.id)) ?? one.id] : []), ago(one.at, locale)], locale)}>{one.id && one.why === 'list' && buttons(one.id, names.get(bare(one.id)) ?? '')}</Row>)}
                    </ul>
                </Card>
            )}

            <Ask open={doing !== null} title={doing ? t(`players.${doing.act}_${doing.list}`) : ''} go={doing ? t(doing.act === 'add' ? 'players.put_on' : 'players.take_off') : ''} pending={act.isPending} error={act.error} onClose={() => setDoing(null)} onGo={() => act.mutate()}>
                <p>{doing?.name && <strong><Name>{doing.name}</Name>{' '}</strong>}<bdi dir='ltr'>{doing?.id}</bdi></p>
                <Quiet>{doing ? t(`players.${doing.act}_${doing.list}_about`) : ''}</Quiet>
                {doing?.list === 'permitted' && doing.act === 'add' && !data.lists.permitted?.ids.length && <p className='valh-wrong'>{t('players.first_permitted')}</p>}
            </Ask>
            <Ask open={undo} title={t('players.undo')} go={t('settings.back_go')} pending={back.isPending} error={back.error} onClose={() => setUndo(false)} onGo={() => back.mutate()}>
                <p>{t('players.undo_about', { list: t(`players.list_${list}`) })}</p>
            </Ask>
            <Ask open={forget} danger title={t('players.forget')} go={t('delete')} pending={clear.isPending} error={clear.error} onClose={() => setForget(false)} onGo={() => clear.mutate()}>
                <p>{t('players.forget_about')}</p>
            </Ask>
        </div>
    );
}
