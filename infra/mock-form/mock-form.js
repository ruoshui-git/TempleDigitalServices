const copy = {
    'zh-CN': {
        title: '外部表单演示',
        description: '请选择一个虚构的活动场次，体验表单填写。',
        legend: '活动场次',
        morning: '上午场',
        afternoon: '下午场',
        finish: '完成演示',
        complete: '演示已完成。请返回服务台。',
    },
    en: {
        title: 'Mock external form',
        description: 'Choose a fictional event time to try the form.',
        legend: 'Event time',
        morning: 'Morning session',
        afternoon: 'Afternoon session',
        finish: 'Finish demo',
        complete: 'Demo complete. Please return to Service Desk.',
    },
};

const form = document.querySelector('#mock-form');
const completion = document.querySelector('#completion');
const language = document.querySelector('#language');

language.addEventListener('click', () => {
    const locale = document.documentElement.lang === 'en' ? 'zh-CN' : 'en';
    document.documentElement.lang = locale;
    document.title = copy[locale].title;
    language.lang = locale === 'en' ? 'zh-CN' : 'en';
    language.textContent = locale === 'en' ? '简体中文' : 'English';
    for (const node of document.querySelectorAll('[data-copy]')) {
        node.textContent = copy[locale][node.dataset.copy];
    }
});

form.addEventListener('submit', (event) => {
    event.preventDefault();
    form.hidden = true;
    completion.hidden = false;
    completion.focus();
});
form.querySelector('button[type="submit"]').disabled = false;
