import type { Meta, StoryObj } from '@storybook/react-vite';
import { Tabs, TabsList, TabsTrigger, TabsContent } from './tabs';
import '../../../css/admin.css';

const meta = { title:'shadcn/Tabs', component:TabsList, args:{variant:'default'}, argTypes:{variant:{control:'select',options:['default','line']}} } satisfies Meta<typeof TabsList>;
export default meta;
type Story = StoryObj<typeof meta>;

const render:Story['render'] = args => <Tabs defaultValue="all" activationMode="manual" className="max-w-2xl">
    <TabsList {...args} aria-label="Статус товаров"><TabsTrigger value="all">Все товары</TabsTrigger><TabsTrigger value="updated"><span aria-hidden="true" className="size-2 rounded-full bg-blue-500"/>С изменениями</TabsTrigger><TabsTrigger value="draft">Черновики</TabsTrigger><TabsTrigger value="disabled" disabled>Недоступно</TabsTrigger></TabsList>
    <TabsContent value="all">Все товары каталога</TabsContent><TabsContent value="updated">Товары с изменениями</TabsContent><TabsContent value="draft">Неопубликованные товары</TabsContent><TabsContent value="disabled">Недоступный раздел</TabsContent>
</Tabs>;

export const Default:Story = {render};
export const Line:Story = {args:{variant:'line'},render};
export const LineNarrow:Story = {args:{variant:'line'},render:args=><div style={{width:320}}>{render(args,{} as never)}</div>};
