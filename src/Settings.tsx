import { Button, Card, Input, Select, Switch, useNavigationBlocker, useServerPermission } from '@pterodactyl/sdk';
import { useMemo, useState } from 'react';
import { sure } from './address';
import { useChange, useRead, type Row, type Sheet, type Value } from './api';
import { Change } from './Changing';
import { Ask, Dot, Name, Pending, Quiet, Small } from './ui';
import { exactly, span, useWords, type Say } from './words';

const GROUPS = ['server', 'world', 'rules'];
const choice = (t: Say, id: string, value: string) => {
    const key = value === '' ? (id === 'preset' ? 'choice.no_preset' : 'choice.unsaid') : `choice.${id}_${value}`;
    const word = t(key);
    return word === key ? value : word;
};
const wrong = (row: Row, value: Value) =>
    row.kind === 'whole' ? typeof value !== 'number' || (row.min !== null && value < row.min) || (row.max !== null && value > row.max) || !Number.isInteger(value) : (row.kind === 'text' || row.kind === 'secret') && (typeof value !== 'string' || value.trim() !== value || value === '');

function Field({ row, value, disabled, onChange }: { row: Row; value: Value; disabled?: boolean; onChange: (value: Value) => void }) {
    const { t } = useWords();
    const [seen, setSeen] = useState(false);
    const id = `valh-${row.id}`;
    const off = disabled || !row.open;
    if (row.kind === 'switch') return <Switch checked={value === true} disabled={off} onChange={onChange} label={t(value ? 'on' : 'off')} />;
    if (row.kind === 'choice') return <Select id={id} disabled={off} value={String(value ?? '')} onChange={(next) => onChange(String(next))} options={row.choices.map((one) => ({ value: one, label: choice(t, row.id, one) }))} />;
    if (row.kind === 'whole') return <Input id={id} type='number' dir='ltr' inputMode='numeric' disabled={off} min={row.min ?? undefined} max={row.max ?? undefined} step={1} aria-invalid={wrong(row, value)} value={value === null ? '' : String(value)} onChange={(event) => onChange(event.target.value === '' ? null : Number(event.target.value))} />;
    if (row.kind === 'secret')
        return (
            <>
                <Input id={id} type={seen ? 'text' : 'password'} dir='ltr' autoComplete='new-password' maxLength={64} disabled={off} placeholder={t(row.set ? 'settings.is_set' : 'settings.not_set')} value={String(value ?? '')} onChange={(event) => onChange(event.target.value)} />
                {!!value && <button type='button' className='valh-link' onClick={() => setSeen(!seen)}>{t(seen ? 'settings.cover' : 'settings.uncover')}</button>}
            </>
        );
    return <Input id={id} dir='auto' maxLength={64} disabled={off} aria-invalid={value !== null && wrong(row, value)} value={String(value ?? '')} onChange={(event) => onChange(event.target.value)} />;
}

export function Settings() {
    const { t, locale, dir } = useWords();
    const writes = useServerPermission('startup.update');
    const query = useRead<Sheet>('settings', 'settings');
    const [values, setValues] = useState<Record<string, Value>>({});
    const [review, setReview] = useState(false);
    const [back, setBack] = useState<{ id: number; at: string; changes: Record<string, Value> } | null>(null);
    const [list, setList] = useState(false);
    const look = useChange<{ changes: Record<string, Value> }, { id: number; at: string }>((api, one) => api.send('post', 'settings/back', { id: one.id, look: true }), (data, one) => { setList(false); setBack({ ...one, ...data }); });
    const data = query.data;
    const rows = useMemo(() => new Map(data?.rows.map((one) => [one.id, one])), [data]);
    const changed = data?.rows.filter((row) => row.id in values && (row.kind === 'secret' || values[row.id] !== row.value)) ?? [];
    // Asked before the browser goes elsewhere, also to another tab of this page.
    useNavigationBlocker(() => changed.length > 0, { confirm: sure(t('leave_page')) });
    if (!data) return <Pending error={query.error} again={query.refetch} />;

    const now = (row: Row): Value => (row.id in values ? values[row.id]! : row.kind === 'secret' ? '' : row.value);
    const set = (row: Row, value: Value) => setValues((old) => (value === row.value || (row.kind === 'secret' && value === '') ? Object.fromEntries(Object.entries(old).filter(([key]) => key !== row.id)) : { ...old, [row.id]: value }));
    const said = (row: Row, value: Value): string =>
        row.kind === 'secret' ? t('settings.hidden') : typeof value === 'boolean' ? t(value ? 'on' : 'off') : row.kind === 'choice' ? choice(t, row.id, String(value ?? '')) : value === null || value === '' ? t('settings.none') : String(value);
    const table = (some: Row[], next: (row: Row) => Value) => (
        <ul className='valh-list valh-scroll' dir={dir}>
            {some.map((row) => (
                <li key={row.id}>
                    <span>{t(`set.${row.id}`)}</span>
                    <strong><Name>{said(row, next(row))}</Name></strong>
                    {row.kind !== 'secret' && <span className='valh-was'>{t('settings.was', { value: said(row, row.value) })}</span>}
                </li>
            ))}
        </ul>
    );
    const value = (id: string) => (rows.get(id) ? now(rows.get(id)!) : null);
    const word = String(values.password ?? '');
    const poor = word && (word.length < 5 ? 'stops.password_short' : [value('name'), value('world')].some((one) => String(one ?? '').includes(word)) ? 'stops.password_inside' : '');
    const bad = !!poor || changed.some((row) => wrong(row, now(row)));
    // What the preset sets, a modifier may set again; the other way round the preset wins.
    const rules = data.rows.filter((row) => row.group === 'rules');

    return (
        <div className='valh-stack'>
            <Quiet>{t('settings.about')}</Quiet>
            {data.before.length > 0 && writes && <Small onClick={() => { look.reset(); setList(true); }}>{t('settings.back')}</Small>}
            {GROUPS.map((group) => (
                <Card key={group} title={t(`group.${group}`)}>
                    <Quiet>{t(`settings.${group}`)}</Quiet>
                    {group === 'rules' && rules.every((row) => !row.open) && writes && <Quiet>{t('settings.rules_shut')}</Quiet>}
                    <div className='valh-fields'>
                        {data.rows.filter((row) => row.group === group).map((row) => (
                            <div key={row.id} className='valh-field'>
                                <div className='valh-about'>
                                    <label id={`valh-${row.id}-label`} htmlFor={`valh-${row.id}`}>
                                        {changed.includes(row) && <Dot tone='warn' />}
                                        {t(`set.${row.id}`)}
                                    </label>
                                    <Quiet>{t(`help.${row.id}`)}</Quiet>
                                    {row.kind === 'whole' && row.usual !== null && <Quiet>{t(row.id === 'backups' ? 'settings.count' : 'settings.seconds', { min: row.min ?? 0, max: row.max ?? 0, usual: row.usual, time: span(Number(now(row) || row.usual) / 60, locale) })}</Quiet>}
                                    {!row.open && <Quiet>{t(row.shut ? 'settings.shut' : 'settings.fixed')}</Quiet>}
                                </div>
                                <div className='valh-control'>
                                    <Field row={row} value={now(row)} disabled={!writes} onChange={(next) => set(row, next)} />
                                    {row.id === 'password' && poor && <p role='alert' className='valh-wrong'>{t(poor)}</p>}
                                </div>
                            </div>
                        ))}
                    </div>
                </Card>
            ))}
            {changed.length > 0 && (
                <div className='valh-save'>
                    <span>{t('settings.changed', { count: changed.length })}</span>
                    <Button isSecondary color='grey' className='valh-text' onClick={() => setValues({})}>{t('discard')}</Button>
                    <Button disabled={bad} onClick={() => setReview(true)}>{t('review')}</Button>
                </div>
            )}
            <Change open={review} title={t('settings.ask')} go={t('save')} state={data.state} later run={(api, how) => api.send('post', 'settings', { ...how, mark: data.mark, values: Object.fromEntries(changed.map((row) => [row.id, now(row)])) })} onClose={() => setReview(false)} onDone={() => setValues({})}>
                {table(changed, now)}
                {'world' in values && <p>{t('settings.world_change')}</p>}
            </Change>
            <Ask open={list} title={t('settings.back')} go={t('job.close')} pending={look.isPending} error={look.error} onClose={() => setList(false)} onGo={() => setList(false)}>
                <Quiet>{t('settings.back_about')}</Quiet>
                <ul className='valh-list valh-scroll'>
                    {data.before.slice(0, 30).map((one) => (
                        <li key={one.id}><span>{exactly(one.at, locale)}</span><Small onClick={() => look.mutate(one)}>{t('settings.compare')}</Small></li>
                    ))}
                </ul>
            </Ask>
            <Change open={back !== null} title={t('settings.back')} go={t('settings.back_go')} state={data.state} later disabled={!back || Object.keys(back.changes).length === 0} run={(api, how) => api.send('post', 'settings/back', { ...how, id: back!.id })} onClose={() => setBack(null)} onDone={() => setValues({})}>
                <p>{t('settings.back_to', { time: back ? exactly(back.at, locale) : '' })}</p>
                {back && (Object.keys(back.changes).length === 0 ? <Quiet>{t('settings.already')}</Quiet> : table(Object.keys(back.changes).map((id) => rows.get(id)).filter((row) => row !== undefined), (row) => back.changes[row.id]!))}
            </Change>
        </div>
    );
}
