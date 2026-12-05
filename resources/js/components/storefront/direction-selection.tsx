import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { serviceChatFrames, serviceChatMotion } from '@/lib/service-chat-motion';
import { Label } from '@/components/ui/label';
import { InputGroup, InputGroupAddon, InputGroupTextarea } from '@/components/ui/input-group';
import { ArrowUpRight, ArrowUp, Monitor, Laptop, Cable, Users, Server, HardDrive, MemoryStick, ListChecks, Network, Wifi, Zap, Router, Video, Presentation, PencilRuler, ScanLine, Printer, Files, Droplets, Plug, BatteryCharging, Battery, Settings, Cpu, CircuitBoard, Fan, Wrench, AppWindow, KeyRound, CalendarDays, RefreshCw } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { ContactDialog } from '@/components/storefront/contact-dialog';
import { HeadingBrand } from '@/components/storefront/heading-brand';

const facts: Record<string, [string, string][]> = {
 workplaces: [['Подберём компьютеры под работу сотрудников', 'Учтём рабочие программы и потребность в мобильной работе. Так конфигурация будет соответствовать повседневным задачам, а не только названию должности.'], ['Проверим имеющуюся технику', 'Сверим модели мониторов и периферии, чтобы включить подходящие устройства в комплект. Это позволит использовать подходящую технику при обновлении рабочих мест.'], ['Согласуем подключения', 'Проверим разъёмы, передачу изображения и питание при выборе док-станции. Это поможет подключить нужные экраны и периферию без несовместимых переходников.'], ['Составим комплекты под роли', 'Разделим рабочие места по задачам и подберём состав для каждой группы сотрудников. В список включим компьютеры, экраны и периферию, которые нужны конкретным сотрудникам.']],
 'servers-storage': [['Подберём сервер под ваши приложения', 'Учтём требования 1С, баз данных или виртуальных машин и планируемую нагрузку. По этим данным подберём платформу и состав конфигурации.'], ['Подберём ёмкость хранилища', 'Сопоставим объём данных, требования к доступу и место для резервных копий. Подберём накопители с учётом требуемой скорости доступа и состава хранилища.'], ['Проверим возможности расширения', 'Изучим текущую конфигурацию и поддержку дополнительных модулей памяти, дисков и контроллеров. Это поможет понять, что можно добавить к существующей системе.'], ['Составим список совместимых компонентов', 'Уточним комплектацию платформы и подберём недостающие процессоры, память и накопители. Заказчик получит согласованный состав, а не только название серверной платформы.']],
 networks: [['Подберём оборудование для подключений', 'Учтём число устройств, скорость портов и запас для расширения сети. Подберём коммутаторы, маршрутизаторы и кабели под эти подключения.'], ['Подберём точки доступа Wi-Fi', 'Сопоставим оборудование с планировкой помещений и количеством клиентов. Отдельно учтём подключение сотрудников и гостей.'], ['Проверим питание PoE', 'Сверим стандарт и бюджет мощности для подключаемых устройств. Это поможет согласовать точки доступа и другие устройства с питающим коммутатором.'], ['Согласуем с действующей сетью', 'Проверим интерфейсы и возможности уже установленного оборудования. Подберём расширение с учётом существующей инфраструктуры.']],
 'meeting-rooms': [['Подберём комплект для видеосвязи', 'Согласуем камеры, микрофоны и терминал с используемой платформой. Проверим, как устройства подключаются друг к другу.'], ['Подберём экран для помещения', 'Учтём расстояние до участников, освещение и задачи показа материалов. Сопоставим дисплей или проектор с условиями комнаты.'], ['Учтём совместную работу', 'Подберём устройства под просмотр, обсуждение и работу с материалами. Уточним необходимость интерактивных функций, чтобы не включать лишние устройства.'], ['Проверим существующую переговорную', 'Сверим модели дисплея, терминала и интерфейсы для подключения новых устройств. Определим, какие элементы можно сохранить и чем дополнить систему.']],
 printing: [['Подберём принтер или МФУ', 'Учтём объём, формат и цветность печати ваших документов. Сопоставим модели с повседневной нагрузкой офиса.'], ['Проверим функции работы с документами', 'Сверим требования к сканированию, копированию, автоподаче и двусторонней печати. Включим в подбор именно те возможности, которые нужны сотрудникам.'], ['Подберём расходные материалы', 'Проверим совместимость картриджей и тонеров по точной модели устройства или артикулу. Это поможет выбрать расходники для конкретного принтера или МФУ.'], ['Подберём подключение и аксессуары', 'Учтём сетевой доступ и проверим принадлежности под выбранную модель. Проверим доступные варианты по модели устройства и нужной функции.']],
 power: [['Подберём ИБП под нагрузку', 'Учтём состав и мощность подключаемого оборудования. Сопоставим модели ИБП с типом нагрузки и условиями использования.'], ['Подберём батарейную конфигурацию', 'Сопоставим фактическую нагрузку с нужным временем автономной работы. Уточним автономность для выбранного ИБП и состава батарей.'], ['Проверим аккумуляторы на замену', 'Сверим напряжение, ёмкость, размеры, разъёмы и состав батарейного блока. Подберём замену под точную модель ИБП.'], ['Согласуем размещение и подключение', 'Проверим разъёмы и совместимость принадлежностей для монтажа и мониторинга. Включим в состав подходящие принадлежности без обещания монтажных работ.']],
 'pc-upgrade': [['Подберём конфигурацию под программы', 'Сопоставим рабочие задачи с текущими ограничениями компьютера. Определим, какие ресурсы нужны новой сборке или модернизации.'], ['Проверим совместимость комплектующих', 'Сверим платформу, разъёмы и поддержку памяти, накопителей и видеокарты. Составим сочетание компонентов, подходящее для выбранной системы.'], ['Проверим питание и охлаждение', 'Учтём требования компонентов, размеры корпуса и возможности охлаждения. Это поможет избежать компонентов, которые не подходят по мощности или габаритам.'], ['Составим список обновления', 'Определим, какие компоненты можно оставить, и подберём недостающие. Заказчик получит перечень для обновления без замены подходящих деталей.']],
 software: [['Подберём программы и редакции', 'Сопоставим нужные функции с доступными вариантами продукта. Выберем редакции под рабочие задачи, а не только по названию программы.'], ['Подберём количество лицензий', 'Учтём число пользователей или устройств и способ использования. Составим перечень под фактический состав рабочих мест.'], ['Уточним условия лицензирования', 'Сверим срок действия и формат поставки выбранного продукта. Это позволит сопоставить предложения на одинаковых условиях.'], ['Проверим варианты продления', 'Учтём текущий продукт, версию и совместимость с вашей инфраструктурой. Уточним, нужен ли новый продукт или продление используемой лицензии.']],
};
const factIcons = {
 workplaces:[Laptop,Monitor,Cable,Users], 'servers-storage':[Server,HardDrive,MemoryStick,ListChecks], networks:[Network,Wifi,Zap,Router], 'meeting-rooms':[Video,Presentation,PencilRuler,ScanLine], printing:[Printer,Files,Droplets,Plug], power:[Zap,BatteryCharging,Battery,Settings], 'pc-upgrade':[Cpu,CircuitBoard,Fan,Wrench], software:[AppWindow,Users,KeyRound,RefreshCw],
};
const conversations: Record<string,[string,string][]> = {
 general: [['Нужно подобрать оборудование для компании.','Расскажите, какие задачи оно должно решать и что уже используете.'],['Есть список моделей, но не уверены в совместимости.','Пришлите список — проверим комплектацию и подключения.'],['Часть техники хотим оставить.','Учтём её модели при подборе нового оборудования.'],['Нужны и компьютеры, и сетевое оборудование.','Согласуем состав по рабочим местам и подключениям.'],['Можно подобрать несколько вариантов?','Укажите требования и бюджет — сопоставим подходящие решения.'],['Как передать вам задачу?','Напишите её здесь и оставьте контакты в форме отправки.']],
 workplaces:[['Мониторы уже есть. Можно их оставить?','Да, сверим модели и разъёмы с новым компьютером.'],['Сотрудники работают в разных программах.','Разделим рабочие места по задачам и подберём комплекты.'],['Нужен ноутбук и внешний экран.','Проверим подключение экрана, док-станцию и питание.'],["Часть команды часто ездит к клиентам.","Тогда отдельно учтём вес ноутбука, автономность и нужные разъёмы."],["А для стационарных мест нужен такой же ноутбук?","Не обязательно. Сопоставим настольный ПК, моноблок и ноутбук с задачами каждого сотрудника."],["Хотим подключать всё одним кабелем.","Проверим, какие функции поддерживает порт ноутбука, и подберём док-станцию."],["У нас разные клавиатуры и мыши.","Пришлите модели, если хотите их сохранить. Учтём подключения при составлении комплекта."],["Как получить общий список для отдела?","Уточним количество мест по ролям и соберём перечень техники и нужного ПО."]],
 'servers-storage':[['Нужен сервер для 1С. С чего начать?','С требований приложения и нагрузки. По ним подберём конфигурацию.'],['В платформе уже есть память и диски?','Комплектация зависит от модели. Проверим состав перед подбором.'],['Хотим позже добавить диски.','Учтём отсеки, контроллер и возможности расширения.'],["У нас уже есть сервер, но не хватает памяти.","Понадобятся модель и текущая конфигурация. Проверим поддерживаемые модули и свободные слоты."],["Для общих файлов обязательно нужен сервер?","Рассмотрим NAS, если основная задача — хранение и доступ к файлам. Для приложений отдельно проверим требования."],["Резервные копии тоже будут занимать место.","Учтём их объём отдельно и уточним, где они должны храниться."],["Диски можем купить позже?","Проверим состав поставки и совместимые накопители. Зафиксируем, какие компоненты входят в конфигурацию."],["Что прислать для начала подбора?","Названия приложений, объём данных и описание нагрузки. Если система уже есть — её модель и состав."]],
 networks:[['Нужно больше сетевых подключений.','Посчитаем порты, уточним скорость и запас на расширение.'],['В переговорной плохо ловит Wi-Fi.','Посмотрим планировку и подберём точки доступа.'],['Точки доступа питаются по кабелю.','Проверим стандарт PoE и бюджет мощности коммутатора.'],["В офисе появятся новые рабочие места.","Заложим нужное число портов и проверим соединения между коммутаторами."],["Гостей надо подключать отдельно.","Учтём гостевой доступ и возможности выбранного сетевого оборудования."],["Можно оставить старый маршрутизатор?","Сверим его модель, интерфейсы и возможности с новой конфигурацией сети."],["У нас несколько помещений с толстыми стенами.","Планировка и материалы стен важны для подбора точек доступа. Посмотрим расположение зон работы."],["Что включите в перечень оборудования?","Согласуем маршрутизаторы, коммутаторы, точки доступа и необходимые подключения под вашу сеть."]],
 'meeting-rooms':[['Нужна видеосвязь для переговорной.','Уточним платформу, размер комнаты и состав оборудования.'],['Экран уже есть. Можно его использовать?','Сверим модель и интерфейсы с комплектом видеосвязи.'],['Нужно вместе работать с материалами.','Учтём интерактивные функции при подборе экрана.'],["Участники сидят далеко от экрана.","Учтём расстояние и размер комнаты при подборе дисплея или проектора."],["В комнате много дневного света.","Это важно для выбора изображения. Сопоставим оборудование с условиями освещения."],["Платформу видеосвязи менять не хотим.","Подберём совместимые камеры, микрофоны и терминал под используемую систему."],["Микрофон уже есть, но хотим новую камеру.","Проверим модели устройств и доступные разъёмы, чтобы согласовать подключения."],["Можно получить комплект целиком?","Составим список устройств для изображения, звука и видеосвязи с проверкой совместимости."]],
 printing:[['Выбираем МФУ для офиса.','Уточним объём печати, формат, цвет и сканирование.'],['Как выбрать подходящий картридж?','Проверим точную модель устройства и артикул.'],['Печатаем с нескольких компьютеров.','Учтём сетевое подключение при подборе устройства.'],["Нам нужно сканировать пачки документов.","Учтём автоподачу и нужные функции сканирования при выборе МФУ."],["Цвет нужен только иногда.","Уточним долю цветной печати и объём документов, затем сопоставим подходящие модели."],["Требуется печатать с двух сторон.","Проверим двустороннюю печать у выбранного устройства, а не только общий список функций серии."],["На картридже есть артикул, а модель принтера не помню.","Начнём с артикула. Для окончательной проверки совместимости уточним и модель устройства."],["Нужны ещё запчасти и принадлежности.","Сверим точное обозначение оборудования и подберём доступные совместимые позиции."]],
 power:[['Нужен ИБП для оборудования.','Начнём с состава нагрузки и нужной автономности.'],['Хотим заменить аккумуляторы.','Сверим модель ИБП, напряжение и размеры батарей.'],['Как узнать время работы без сети?','Сопоставим фактическую нагрузку с батарейной конфигурацией.'],["Подключим несколько разных устройств.","Пришлите их модели. Учтём суммарную нагрузку, разъёмы и условия подключения."],["Батареи похожи по размеру. Этого достаточно?","Нет, также проверим напряжение, ёмкость, клеммы и количество батарей в блоке."],["ИБП будет стоять в стойке.","Учтём формат размещения и совместимые монтажные принадлежности."],["Хотим следить за состоянием питания.","Проверим возможности мониторинга и подходящие принадлежности для выбранного ИБП."],["Что получим после подбора?","Согласованный состав ИБП, батарей и нужных аксессуаров под вашу нагрузку."]],
 'pc-upgrade':[['Компьютеру не хватает скорости.','Посмотрим программы и текущие комплектующие.'],['Можно сохранить корпус и питание?','Проверим размеры, мощность и охлаждение под обновление.'],['Хотим добавить память и SSD.','Сверим поддержку и разъёмы материнской платы.'],["Не уверены, что именно тормозит работу.","Опишите программы и ограничения. Сопоставим их с текущим процессором, памятью и накопителями."],["Новая видеокарта поместится в корпус?","Проверим габариты, свободное место и требования к питанию и охлаждению."],["Часть деталей хотим купить позже.","Согласуем текущий этап обновления и совместимость с тем, что планируете добавить."],["Нужен компьютер с нуля.","Подберём процессор, плату, память, накопители, корпус, питание и охлаждение под рабочие задачи."],["Сборка и перенос данных тоже входят?","Состав этих работ согласуем отдельно. Сейчас подготовим перечень совместимых комплектующих."]],
 software:[['Нужны лицензии для сотрудников.','Уточним программы и число пользователей или устройств.'],['Редакции отличаются только ценой?','Сопоставим функции и условия использования.'],['У нас уже есть лицензия.','Проверим текущую версию и варианты продления.'],["Часть сотрудников работает с нескольких устройств.","Учтём способ использования и проверим, к пользователю или устройству относится лицензия."],["Нужен определённый срок использования.","Сопоставим срок действия и формат поставки доступных лицензий."],["Программа должна работать с нашей системой.","Уточним версии и требования, чтобы проверить совместимость с инфраструктурой."],["Нужны программные компоненты для видеосвязи.","Учтём платформу, оборудование и необходимые функции при выборе продукта."],["Что указать в запросе на продление?","Название продукта, текущую версию и количество лицензий. По ним проверим варианты продолжения использования."]],
};
type SentMessage = { text:string; confirmedAt:string };
const clockText = (date:string) => new Date(date).toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit'});
function SelectionDialogue({ directionKey, editing, sent }: { directionKey:string; editing:boolean; sent:SentMessage[] }) {
 const messages = conversations[directionKey].flat();
 const [history,setHistory] = useState<number[]>([0]);
 const nextId=useRef(1);
 const [typing,setTyping]=useState<number|null>(null);
 const animations=useRef<Animation[]>([]);
 const programmaticScroll=useRef(false);
 const arrivalTimes=useRef(new Map<number,string>());
 const [clockReady,setClockReady]=useState(false);
 const removedHeight=useRef(0);
 const previousTops=useRef(new Map<string,number>());
 const [visible,setVisible] = useState(false);
 const [reduced,setReduced] = useState(false);
 const viewport = useRef<HTMLDivElement>(null);
 const follow = useRef(true);
 useEffect(()=>{
  arrivalTimes.current.set(0,new Date().toISOString());setClockReady(true);
  const preference=window.matchMedia('(prefers-reduced-motion: reduce)');
  const update=()=>{setReduced(preference.matches);if(preference.matches){setTyping(null);setHistory(Array.from({length:Math.min(10,messages.length)},(_,i)=>i));nextId.current=Math.min(10,messages.length);}};
  update(); preference.addEventListener('change',update);
  const observer=new IntersectionObserver(([entry])=>setVisible(entry.isIntersecting),{threshold:.2});
  if(viewport.current)observer.observe(viewport.current);
  return ()=>{observer.disconnect();preference.removeEventListener('change',update);};
 },[messages.length]);
 useEffect(()=>{
  if(editing || reduced || !visible) return;
  let timer:number;
  const snapshot=()=>{previousTops.current=new Map([...viewport.current!.querySelectorAll<HTMLElement>('[data-illustration-message]')].map(node=>[node.dataset.illustrationMessage!,node.getBoundingClientRect().top]));};
  // Reading time follows the preceding visible reply, independently of entry motion.
  const readingDelay=1800+Math.min(1400,messages[history[history.length-1]%messages.length].length*14);
  const schedule=()=>{timer=window.setTimeout(tick,typing!==null?900:nextId.current%2===1?readingDelay-900:readingDelay);};
  const tick=()=>{
   const pane=viewport.current;
   if(!pane || document.hidden){schedule();return;}
   if(typing!==null){snapshot();setTyping(null);return;}
   if(history.length>=10){
    const first=pane.querySelector<HTMLElement>('[data-illustration-message]');
    const second=first?.nextElementSibling as HTMLElement | null;
    if(!first || !second || first.getBoundingClientRect().bottom>pane.getBoundingClientRect().top+12){schedule();return;}
    removedHeight.current=second.offsetTop-first.offsetTop;
    arrivalTimes.current.delete(history[0]);
   }
   snapshot();
   const id=nextId.current++;
   if(id%2===1)setTyping(id);
   arrivalTimes.current.set(id,new Date().toISOString());
   setHistory(previous=>[...(previous.length>=10?previous.slice(1):previous),id]);
  };
  schedule();return ()=>window.clearTimeout(timer);
 },[editing,reduced,visible,history,typing,messages.length]);
 useLayoutEffect(()=>{
  const pane=viewport.current;if(!pane)return;
  animations.current.forEach(animation=>animation.cancel());
  animations.current=[];
  programmaticScroll.current=true;
  if(removedHeight.current)pane.scrollTop=Math.max(0,pane.scrollTop-removedHeight.current);
  removedHeight.current=0;
  if(follow.current)pane.scrollTop=Math.max(0,pane.scrollHeight-pane.clientHeight);
  if(!reduced){
   for(const node of pane.querySelectorAll<HTMLElement>('[data-illustration-message]')){
    const before=previousTops.current.get(node.dataset.illustrationMessage!);
    const isNew=before===undefined;
    const delta=isNew?24:before-node.getBoundingClientRect().top;
    if(isNew || Math.abs(delta)>.5)animations.current.push(node.animate(serviceChatFrames(delta,isNew),serviceChatMotion));
   }
  }
  previousTops.current.clear();
  // Scroll position is committed once; the same spring moves old and new rows.
  // This also covers the first overflow frame, without scroll + transform drift.
  const frame=requestAnimationFrame(()=>{programmaticScroll.current=false;});
  return ()=>{cancelAnimationFrame(frame);programmaticScroll.current=false;animations.current.forEach(animation=>animation.cancel());};
 },[history,sent.length,reduced]);
 const stopFollowing=()=>{animations.current.forEach(animation=>animation.cancel());programmaticScroll.current=false;follow.current=false;};
 return <div ref={viewport} className="direction-dialogue-history" role="region" aria-label="Иллюстрация беседы о подборе" tabIndex={0} onWheel={stopFollowing} onTouchStart={stopFollowing} onKeyDown={event=>{if(["ArrowUp","ArrowDown","Home","End","PageUp","PageDown"].includes(event.key))stopFollowing();}} onScroll={event=>{if(programmaticScroll.current)return;const e=event.currentTarget;follow.current=e.scrollHeight-e.clientHeight-e.scrollTop<24;}}>
  <div className="direction-dialogue-history-content">{history.map(id=>{const index=id%messages.length; const text=messages[index]; return <div data-illustration-message={id} className={index%2===0?'direction-message direction-message-user direction-history-message':'direction-message direction-history-message'} key={id}>
   {index%2===1 && <span className="direction-message-avatar" aria-hidden="true"><img src="/images/logo_text.svg" width="32" height="32" alt=""/></span>}
   <div className="direction-message-content"><div className="direction-message-meta" data-service-text="meta"><span className="direction-message-author">{index%2===1?'Алтех':'Запрос на подбор'}</span>{!reduced && clockReady && arrivalTimes.current.has(id) && <time dateTime={arrivalTimes.current.get(id)} aria-label="Время появления реплики">{clockText(arrivalTimes.current.get(id)!)}</time>}</div><div className="direction-message-bubble" data-typing={typing===id || undefined}><p key={typing===id?'typing':'answer'} className={index%2===1 && typing!==id?'direction-answer-reveal':undefined} data-service-text="prose" aria-hidden={typing===id || undefined}>{text}</p>{typing===id && <span className="direction-typing" role="status" aria-label="Продолжение беседы"><i/><i/><i/></span>}</div></div>
  </div>; })}
  {sent.map((item,index)=><div className="direction-message direction-message-user" key={'sent-'+index}><div className="direction-message-content"><div className="direction-message-meta" data-service-text="meta"><span className="direction-message-author">Вы</span><time dateTime={item.confirmedAt} aria-label="Время подтверждения отправки">{clockText(item.confirmedAt)}</time></div><div className="direction-message-bubble"><p data-service-text="prose">{item.text || 'Запрос на подбор'}</p></div></div></div>)}
  {sent.length > 0 && <div className="direction-message"><span className="direction-message-avatar" aria-hidden="true"><img src="/images/logo_text.svg" width="32" height="32" alt=""/></span><div className="direction-message-content"><div className="direction-message-meta" data-service-text="meta"><span className="direction-message-author">Алтех</span><time dateTime={sent[sent.length-1].confirmedAt} aria-label="Время подтверждения заявки">{clockText(sent[sent.length-1].confirmedAt)}</time></div><div className="direction-message-bubble"><p role="status" data-service-text="prose">Заявка получена. Ответим по указанным контактам.</p></div></div></div>}
  </div>
 </div>;
}
export function DirectionFacts({ directionKey }: { directionKey: string }) {
 return <section id="direction-facts" className="direction-facts direction-card-group" aria-label="Что важно при подборе">{facts[directionKey].map(([title,text], index) => { const Icon = factIcons[directionKey as keyof typeof factIcons][index]; return <div className="service-detail-copy" key={title}><Icon className="direction-fact-icon" size={24} aria-hidden="true"/><h2 data-service-text="heading">{title}</h2><p data-service-text="prose">{text}</p></div>; })}</section>;
}
export function DirectionConversation({ service, directionKey }: { service: string; directionKey: string }) {
 const [message,setMessage] = useState('');
 const [editing,setEditing] = useState(false);
 const [sent,setSent] = useState<SentMessage[]>([]);
 const confirm = (text: string) => { setSent(previous => [...previous,{text,confirmedAt:new Date().toISOString()}]); setMessage(''); };
 return <section id="direction-request" className="direction-support" aria-labelledby="direction-support-title">
  <header className="storefront-section-heading storefront-popular-heading"><h2 id="direction-support-title">обсудить вашу задачу с командой <HeadingBrand>алтех</HeadingBrand></h2></header>
  <div className="direction-support-grid">
   <div className="direction-conversation">
    <SelectionDialogue directionKey={directionKey} editing={editing || !!message || sent.length > 0} sent={sent} />
    <div className="direction-chat-compose" onClick={event=>{if(!(event.target as HTMLElement).closest('button,a,input,textarea,[role="button"]'))event.currentTarget.querySelector('textarea')?.focus();}} onFocusCapture={()=>setEditing(true)} onBlurCapture={event=>{if(!event.currentTarget.contains(event.relatedTarget))setEditing(false);}}><Label className="sr-only" htmlFor="direction-task">Ваше сообщение</Label><InputGroup><InputGroupTextarea id="direction-task" value={message} onChange={event=>setMessage(event.target.value)} maxLength={1000} rows={1} placeholder="Напишите вашу задачу"/><InputGroupAddon align="block-end" className="direction-chat-toolbar"><ContactDialog service={service} label="Отправить сообщение" iconOnly icon={<ArrowUp size={18} aria-hidden="true"/>} className="direction-chat-submit" disabled={!message.trim()} initialMessage={message} onMessageChange={setMessage} onSuccess={confirm}/></InputGroupAddon></InputGroup></div>
   </div>
   <div className="direction-support-links direction-card-group">
    <div className="direction-support-card"><div className="service-detail-copy"><h3 data-service-text="heading">Почта</h3><p data-service-text="prose">Напишите напрямую на office@rualtech.ru.</p></div><Button asChild variant="outline" className="direction-contact-button [&>svg]:order-last"><a href="mailto:office@rualtech.ru">Написать на почту <ArrowUpRight size={16}/></a></Button></div>
    <div className="direction-support-card"><div className="service-detail-copy"><h3 data-service-text="heading">Телефон</h3><p data-service-text="prose">Обсудите задачу с нами: +7 (495) 275-35-33.</p></div><Button asChild variant="outline" className="direction-contact-button [&>svg]:order-last"><a href="tel:+74952753533">Позвонить <ArrowUpRight size={16}/></a></Button></div>
    <div className="direction-support-card"><div className="service-detail-copy"><h3 data-service-text="heading">Запрос на подбор</h3><p data-service-text="prose">Опишите свою задачу и оставьте контакты для ответа.</p></div><ContactDialog service={service} secondary className="direction-contact-button [&>svg]:order-last" icon={<ArrowUpRight size={16}/>} label="Написать Алтех" initialMessage={message} onMessageChange={setMessage} onSuccess={confirm} /></div>
   </div>
  </div>
 </section>;
}
