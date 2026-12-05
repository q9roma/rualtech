import type { ProviderProgress } from './catalog-provider-progress';
export type ExecutionState = { id: string; conversation_id: string; status: string; terminal: boolean; provider_progress?: ProviderProgress | null };
type Transport = (method: 'get'|'post', url: string, body?: unknown) => Promise<{execution: ExecutionState}>;
const terminal = new Set(['completed', 'cancelled', 'failed', 'expired']);

/** One reserved execution owns both polling and cancellation; cancel never aborts its monitor. */
export class CatalogExecutionClient {
    readonly controller = new AbortController();
    private ready = false;
    private stopping = false;
    private cancelling = false;
    private state?: ExecutionState;
    private enqueueError?: unknown;
    private readonly base: string;
    constructor(readonly id: string, readonly conversation: string, private transport: Transport,
        private status: (message: string) => void, private pause = (ms: number) => new Promise<void>(resolve => setTimeout(resolve, ms))) {
        this.base = '/admin/assistant/conversations/' + conversation + '/executions';
    }
    private accept(data: {execution: ExecutionState}) {
        const value = data.execution;
        if (!value || value.id !== this.id || value.conversation_id !== this.conversation) throw new Error('Invalid execution');
        // A delayed run/cancel response must not roll back an observed terminal outcome.
        if (!this.state?.terminal) this.state = {...value, terminal: terminal.has(value.status)};
        return this.state!;
    }
    async cancel() {
        if(this.state?.terminal)return;
        this.stopping = true;
        this.status('Запрашиваю остановку…');
        if (!this.ready || this.cancelling || this.state?.terminal) return;
        this.cancelling = true;
        try {
            const state = this.accept(await this.transport('post', this.base+'/'+this.id+'/cancel'));
            this.status(state.terminal ? 'Обновляю диалог…' : 'Останавливаю выполнение на сервере…');
        } catch {
            if (!this.controller.signal.aborted) this.status('Остановка не подтверждена. Нажмите «Остановить» ещё раз; проверяю состояние.');
        } finally {this.cancelling = false;}
    }
    async run(body: unknown) {
        try {this.accept(await this.transport('post', this.base, {execution_id:this.id}));}
        catch(error){
            const status=(error as {response?:{status?:number}})?.response?.status;
            if(status&&[401,403,404,419,422,429].includes(status))throw error;
            // A lost reservation response is not permission to enqueue another paid run.
            this.enqueueError=error;this.ready=true;
            this.status('Проверяю, принят ли запрос сервером…');
            return this.monitor(true);
        }
        this.ready = true;
        if (this.controller.signal.aborted) throw new Error('Detached');
        if (this.stopping) await this.cancel();
        else {
            try {this.accept(await this.transport('post', this.base+'/'+this.id+'/run', body));}
            catch (error) {if (!this.stopping) this.enqueueError=error;this.status('Проверяю, принят ли запрос сервером…');}
        }
        return this.monitor(true);
    }
    /** Reattach after reload: never register or enqueue a second execution. */
    async resume() { this.ready=true;return this.monitor(false); }
    /** A completed run is not delivered until its persisted history has been read. */
    async recover<T>(read:()=>Promise<T>):Promise<T> {
        while(!this.controller.signal.aborted){
            try{return await read();}
            catch(error){
                const status=(error as {response?:{status?:number}})?.response?.status;
                if(status&&[401,403,404,419,422].includes(status))throw error;
                if(!this.controller.signal.aborted)this.status('Ответ обработан сервером. Восстанавливаю историю после потери связи…');
                await this.pause(1500);
            }
        }
        throw new Error('Detached');
    }
    private async monitor(cancelReserved:boolean) {
        while (!this.controller.signal.aborted) {
            if (this.state?.terminal) {
                if (this.enqueueError && this.state.status==='cancelled') throw this.enqueueError;
                return this.state;
            }
            try {
                const state = this.accept(await this.transport('get', this.base+'/'+this.id));
                if (state.terminal) return state;
                if (state.status === 'reserved' && cancelReserved) {
                    // A failed/uncertain enqueue must not start paid work again automatically.
                    await this.cancel();
                } else this.status(state.status==='cancel_requested' ? 'Останавливаю выполнение на сервере…' : this.stopping ? 'Проверяю остановку…' : 'Готовлю ответ…');
            } catch (error) {
                const status=(error as {response?:{status?:number}})?.response?.status;
                if (status && [401,403,404,419].includes(status)) throw error;
                if (!this.controller.signal.aborted) this.status('Нет связи с сервером. Проверяю состояние; текст сохранён.');
            }
            await this.pause(1500);
        }
        throw new Error('Detached');
    }
}
