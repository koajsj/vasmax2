import { createApp } from 'vue'
import {
    create,
    NAlert,
    NButton,
    NCard,
    NConfigProvider,
    NDataTable,
    NForm,
    NFormItem,
    NInput,
    NModal,
    NSelect,
    NSpace,
    NSpin,
    NTag,
} from 'naive-ui'
import App from './App.vue'
import './user.css'

createApp(App)
    .use(
        create({
            components: [
                NAlert,
                NButton,
                NCard,
                NConfigProvider,
                NDataTable,
                NForm,
                NFormItem,
                NInput,
                NModal,
                NSelect,
                NSpace,
                NSpin,
                NTag,
            ],
        }),
    )
    .mount('#app')
