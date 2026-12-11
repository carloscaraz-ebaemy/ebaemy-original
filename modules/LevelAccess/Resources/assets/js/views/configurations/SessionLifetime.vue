<template>
    <div class="row" v-if="form.is_tenant_session_lifetime_enabled">
        <div class="col-md-4 mt-4">
            <label class="control-label">
                Duración de la sesión
                <span v-if="showNewBadge" class="sl-new-pill">Nuevo</span>
                <el-tooltip class="item"
                    content="Horas sin uso tras las que el sistema pide la contraseña otra vez. También limita «Recordarme en este equipo» (1 a 24 h)."
                    effect="dark"
                    placement="top-start">
                    <i class="fa fa-info-circle"></i>
                </el-tooltip>
            </label>
            
            <div :class="{'has-danger': errors.session_lifetime}" class="form-group">
                <el-input-number 
                    v-model="form.session_lifetime"
                    :min="1"
                    :max="24"
                    :step="1"
                    :precision="2"
                    @change="submit">
                </el-input-number>
                <small v-if="errors.session_lifetime" class="form-control-feedback" v-text="errors.session_lifetime[0]"></small>
            </div>
        </div>
    </div>
</template>

<script>
// Desde 2026-12-11 este tiempo también limita «Recordarme en este equipo».
const NOVEDAD_SESION_HASTA = new Date('2027-01-22T23:59:59');


export default {
    props: [],
    data() {
        return {
            errors: {},
            form: {
                session_lifetime: 0,
                is_tenant_session_lifetime_enabled: false
            },
            resource: 'configurations-session-lifetime',
            showNewBadge: new Date() <= NOVEDAD_SESION_HASTA
        }
    },
    created() 
    {
        this.getData()
    },
    methods: 
    {
        getData() 
        {
            this.$http.get(`/${this.resource}/data`)
                    .then(response => {
                        this.form = response.data
                    })
        },
        submit() 
        {
            this.$http.post(`/${this.resource}`, this.form)
                    .then(async (response) => {
                        const data = response.data

                        if (data.success) 
                        {
                            this.$message.success(data.message)
                            await this.sleep(800)
                            location.reload()
                        } 
                        else 
                        {
                            this.$message.error(data.message)
                        }

                    }).catch(error => {

                        if (error.response.status === 422) 
                        {
                            this.errors = error.response.data
                        } 
                        else 
                        {
                            console.log(error)
                        }
                    })
        },
        sleep(ms) 
        {
            return new Promise(resolve => setTimeout(resolve, ms))
        },
    }
}
</script>

<style scoped>
.sl-new-pill {
    display: inline-block; font-size: 9px; font-weight: 700; letter-spacing: .05em;
    text-transform: uppercase; color: #fff; background: #6366f1; border-radius: 4px;
    padding: 1px 5px; margin-left: 4px; vertical-align: 1px;
    animation: sl-pulse 2s ease-in-out infinite;
}
@keyframes sl-pulse {
    0%, 100% { box-shadow: 0 0 0 0 rgba(99, 102, 241, .5); }
    50% { box-shadow: 0 0 0 4px rgba(99, 102, 241, 0); }
}
@media (prefers-reduced-motion: reduce) {
    .sl-new-pill { animation: none; }
}
</style>
