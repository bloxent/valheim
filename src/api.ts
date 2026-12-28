import { http, useCurrentServerRequired } from '@pterodactyl/sdk';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { answered } from './here';

export type Value = string | number | boolean | null;
export interface Job {
    id: number;
    kind: string;
    status: 'running' | 'done' | 'failed';
    step: string;
    note: string | null;
    at: string;
    about: { name?: string; count?: number };
    with: Record<string, string | number>;
    part: [number, number] | null;
}
export interface Overview {
    state: string;
    reads: boolean;
    memory: { now: number; limit: number };
    up: number;
    job: Job | null;
    next: number | null;
    address: string | null;
    name: string | null;
    world: string | null;
    crossplay: boolean;
    public: boolean;
    count: number | null;
    names: string[];
    version: string | null;
    code: string | null;
    day: number | null;
    saved: number | null;
    ready: boolean;
    problems: { word: string; level: 'bad' | 'note'; about: Record<string, string | number>; to: string | null }[];
}
export interface Row {
    id: string;
    group: string;
    kind: 'switch' | 'choice' | 'whole' | 'text' | 'secret';
    value: Value;
    set: boolean;
    usual: number | null;
    min: number | null;
    max: number | null;
    choices: string[];
    open: boolean;
    shut: boolean;
}
export interface Sheet {
    state: string;
    rows: Row[];
    mark: string;
    before: { id: number; at: string }[];
}
export type List = 'admin' | 'banned' | 'permitted';
export interface People {
    state: string;
    count: number | null;
    reads: boolean;
    keeps: boolean;
    loader: boolean;
    lists: Partial<Record<List, { ids: string[]; mark: string; before: { id: string; at: string }[] }>>;
    on: { name: string; id: string | null; since: number }[];
    people: { id: string; name: string; last: number | null }[];
    refused: { why: string; id: string | null; at: number }[];
}
export interface Arrival {
    name: string;
    kind: 'zip' | 'pair' | 'half';
    size: number;
    changed: string;
}
export interface World {
    name: string;
    there: boolean;
    kind: 'folder' | 'pair';
    used: boolean;
    open: boolean;
    size: number | null;
    changed: string;
    seed: string | null;
    whole: boolean;
    backups: { id: string; at: string; size: number | null }[];
}
export interface Worlds {
    state: string;
    /** False: the server runs with other settings than it was started with, so any world may be the open one. */
    sure: boolean;
    worlds: World[];
    copies: { id: string; at: string; of: string; why: string; by: string | null; size: number; packed: boolean }[];
    arrivals: Arrival[];
    folder: string;
    most: number;
    now: string;
    chooses: boolean;
}
export type Sides = 'both' | 'server' | 'client' | null;
export interface Mod {
    id: string;
    folder: string;
    on: boolean;
    name: string;
    owner: string | null;
    version: string | null;
    about: string | null;
    needs: string[];
    sides: Sides;
}
export interface Mods {
    state: string;
    open: boolean;
    /** The start command names the loader. */
    loads: boolean;
    loader: { there: boolean; version: string | null };
    mods: Mod[];
    gone: { id: string; name: string; at: string }[];
    arrivals: Arrival[];
    configs: { file: string; size: number; changed: string }[];
    folder: string;
}
export interface Found {
    owner: string;
    name: string;
    about: string;
    downloads: number;
    updated: string;
    old: boolean;
    sides: Sides;
}
export interface Install {
    about: { owner: string; name: string; version: string; about: string; page: string; old: boolean; sides: Sides };
    versions: { version: string; at: string }[];
    items: { owner: string; name: string; version: string; sides: Sides; old: boolean; loader: boolean; now: string | null; act: 'new' | 'update' | 'stays' }[];
}
export interface News {
    news: { id: string; owner: string; name: string; version: string; newer: boolean; old: boolean }[];
    missed: number;
}
export interface CfgRow {
    id: number;
    section: string;
    key: string;
    kind: 'switch' | 'choice' | 'whole' | 'number' | 'text' | 'secret';
    value: string | null;
    set: boolean;
    usual: string | null;
    about: string;
    choices: string[];
    some: string | null;
    min: number | null;
    max: number | null;
}
export interface Config {
    file: string;
    state: string;
    mark: string;
    rows: CfgRow[];
    before: { id: string; at: string }[];
}
export interface Restart {
    on: boolean;
    times: string[];
    days: number[];
    zone: string;
    copy: boolean;
    wait: number;
}
export interface Plan {
    state: string;
    restart: Restart | null;
    next: number | null;
    note: string | null;
    done: Job[];
}

/** The word a refusal of ours carries. */
export const stopOf = (error: unknown) => (error as { response?: { data?: { stop?: string } } } | null)?.response?.data?.stop;
export const aboutOf = (error: unknown) => (error as { response?: { data?: { about?: Record<string, string | number> } } } | null)?.response?.data?.about ?? {};
export const refuse = (stop: string, about = {}) => ({ response: { data: { stop, about } } });

export function useApi() {
    const server = useCurrentServerRequired();
    const uuid = server.attributes.uuid;
    const base = `/api/client/servers/${uuid}/extensions/valheim`;
    const client = useQueryClient();
    const key = (name: string) => ['valheim', uuid, name];
    return {
        uuid,
        key,
        client,
        /** Everything on the page may be old after a change. The question whether the page is shown at all, and what stands at Thunderstore, is not. */
        renew: () => client.invalidateQueries({ queryKey: ['valheim', uuid], predicate: (query) => !['here', 'store'].includes(String(query.queryKey[2])) }),
        get: async <T>(path: string, params?: object) => answered<T>((await http.get<T>(`${base}/${path}`, { params, timeout: 60_000 })).data),
        send: async <T>(method: 'post' | 'put' | 'delete', path: string, data?: unknown) => answered<T>((await http.request<T>({ method, url: `${base}/${path}`, data, timeout: 120_000 })).data),
        power: (signal: 'start') => http.post(`/api/client/servers/${uuid}/power`, { signal }),
    };
}
export type Api = ReturnType<typeof useApi>;

/** A part of the page: asked once, again after a while or on request. */
export function useRead<T>(name: string, path: string, options: { every?: number | false; enabled?: boolean; params?: object; stale?: number } = {}) {
    const api = useApi();
    return useQuery({ queryKey: options.params ? [...api.key(name), options.params] : api.key(name), queryFn: () => api.get<T>(path, options.params), staleTime: options.stale ?? 8000, retry: false, refetchInterval: options.every ?? false, enabled: options.enabled ?? true });
}

export function useChange<T, V = void>(run: (api: Api, value: V) => Promise<T>, done?: (data: T, value: V) => void) {
    const api = useApi();
    return useMutation({
        mutationFn: (value: V) => run(api, value),
        onSuccess: (data, value) => {
            void api.renew();
            done?.(data, value);
        },
    });
}

/** Sends a file straight to the node, as the file manager of the panel does. */
export async function upload(api: Api, what: 'worlds' | 'mods', file: File, onPercent: (percent: number) => void) {
    const to = await api.send<{ url: string; folder: string; most: number }>('post', `${what}/upload`);
    if (to.most && file.size > to.most * 1_048_576) throw refuse('too_large', { most: to.most, folder: to.folder });
    const body = new FormData();
    body.append('files', file, file.name);
    await new Promise<void>((resolve, reject) => {
        const fail = () => reject(refuse('upload'));
        const request = new XMLHttpRequest();
        request.upload.onprogress = (event) => event.lengthComputable && onPercent(Math.round((100 * event.loaded) / event.total));
        request.onload = () => (request.status < 300 ? resolve() : fail());
        request.onerror = fail;
        request.open('POST', `${to.url}&directory=${encodeURIComponent(to.folder)}`);
        request.send(body);
    });
}
