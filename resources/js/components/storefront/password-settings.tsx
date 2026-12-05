import { useState } from 'react';
import { useForm, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
export function PasswordSettings({ compact = false, onOpenChange }: { compact?: boolean; onOpenChange?: (open: boolean) => void }) {
    const { url } = usePage();
    const [open, setOpen] = useState(() => url.includes('settings=password'));
    const [success, setSuccess] = useState(false);
    const form = useForm({ current_password: '', password: '', password_confirmation: '' });
    return <Dialog open={open} onOpenChange={value => { if (form.processing) return; setOpen(value); onOpenChange?.(value); form.reset(); form.clearErrors(); setSuccess(false); }}>
        <DialogTrigger asChild><Button variant={compact ? "default" : "outline"}>{compact ? "Настройки" : "Сменить пароль"}</Button></DialogTrigger>
        <DialogContent className="customer-account-settings" onInteractOutside={event => { if (form.processing) event.preventDefault(); }} onEscapeKeyDown={event => { if (form.processing) event.preventDefault(); }}>
            <DialogHeader><DialogTitle>Сменить пароль</DialogTitle><DialogDescription>Введите текущий пароль и новый — от 12 до 128 символов.</DialogDescription></DialogHeader>
            {success ? <div className="customer-account-password-success"><p role="status">Пароль изменён. В следующий раз используйте новый пароль для входа.</p><Button onClick={() => { setOpen(false); onOpenChange?.(false); }}>Готово</Button></div> : <form onSubmit={event => { event.preventDefault(); form.put('/account/password', { preserveScroll: true, onSuccess: () => setSuccess(true), onFinish: () => form.reset() }); }}>
                {(['current_password', 'password', 'password_confirmation'] as const).map(field => <div className="customer-account-field" key={field}>
                    <Label htmlFor={`account-${field}`}>{field === 'current_password' ? 'Текущий пароль' : field === 'password' ? 'Новый пароль' : 'Повторите новый пароль'}</Label>
                    <Input id={`account-${field}`} type="password" autoComplete={field === 'current_password' ? 'current-password' : 'new-password'} value={form.data[field]} onChange={event => form.setData(field, event.target.value)} required maxLength={128} minLength={field === 'current_password' ? undefined : 12} disabled={form.processing} aria-invalid={!!form.errors[field]} aria-describedby={form.errors[field] ? `account-${field}-error` : undefined} />
                    {form.errors[field] && <p id={`account-${field}-error`} role="alert" className="customer-account-error">{form.errors[field]}</p>}
                </div>)}
                <Button type="submit" disabled={form.processing}>{form.processing ? 'Сохраняем…' : 'Сохранить пароль'}</Button>
            </form>}
        </DialogContent>
    </Dialog>;
}
