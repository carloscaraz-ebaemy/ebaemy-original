<?php

namespace App\Providers;

use App\Models\Tenant\Document;
use App\Observers\DocumentObserver;
use App\Services\FeatureGate;
use App\Services\Tenant\ItemVariantService;
use App\Services\Tenant\ReplicaConnectionManager;
use App\Services\Tenant\TenantContextService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Modules\LevelAccess\Helpers\SessionLifetimeHelper;


class AppServiceProvider extends ServiceProvider
{
	public function boot()
	{
		// Clave/modelo de Claude guardados en el SuperAdmin (vacío = .env). Ver AiSettings.
		\App\Services\System\AiSettings::apply();

		// Evitar ejecutar en consola; aplicar sólo en contexto web
		if (!app()->runningInConsole()) {
			SessionLifetimeHelper::setTenantSessionLifetime();
		}

		// Guard runtime: si APP_DEBUG=true en producción, log CRITICAL.
		// Stack traces + queries SQL + paths internos se exponen en errores HTTP.
		// Defensa en profundidad — el ops debe ver esto y corregir .env inmediatamente.
		if (config('app.debug') === true && app()->environment('production')) {
			\Log::critical('APP_DEBUG=true en producción — riesgo de exposición de info sensible. Cambiar a false en .env');
		}

		if (config('tenant.force_https')) {
			URL::forceScheme('https');
		}
		Document::observe(DocumentObserver::class);
		\App\Models\Tenant\Item::observe(\App\Observers\ItemPriceObserver::class);
		// Auto-publica a Saga Falabella al crear/editar productos (Fase 4).
		\App\Models\Tenant\Item::observe(\App\Observers\MarketplaceItemObserver::class);
		// Distribuir catálogo a tiendas hijas (PRO 9): ítem, variantes e imágenes
		\App\Models\Tenant\Item::observe(\App\Observers\CatalogDistributionObserver::class);
		\App\Models\Tenant\ItemVariant::saved(fn ($v) => (new \App\Observers\CatalogDistributionObserver)->variantSaved($v));
		\App\Models\Tenant\ItemVariant::deleted(fn ($v) => (new \App\Observers\CatalogDistributionObserver)->variantDeleted($v));
		\App\Models\Tenant\ItemImage::saved(fn ($i) => (new \App\Observers\CatalogDistributionObserver)->imageSaved($i));
		\App\Models\Tenant\ItemImage::deleted(fn ($i) => (new \App\Observers\CatalogDistributionObserver)->imageDeleted($i));

		// Deja rastro en `audit_logs` de altas, bajas y cambios de permisos de
		// usuario. Lo lee el módulo 6 del agente de seguridad; el agente no
		// escribe aquí. Solo audita campos de permiso/estado, no cada update.
		\App\Models\Tenant\User::observe(\App\Observers\UserSecurityObserver::class);

		// Alta y cambios de datos de clientes/proveedores en `audit_logs`;
		// los muestra la Vista 360° del cliente.
		\App\Models\Tenant\Person::observe(\App\Observers\PersonAuditObserver::class);

		// Macro DB::replica() — devuelve la conexión de solo-lectura (réplica)
		// si TENANT_REPLICA_HOST está configurado, o la primaria como fallback.
		// Uso: DB::replica()->table('documents')->where(...)->get();
		DB::macro('replica', function () {
			return app(ReplicaConnectionManager::class)->connection();
		});

		// L4 — Feature Gate: integración con Laravel Gate
		// Permite usar Gate::allows('feature:ecommerce') en código y
		// @can('feature:ecommerce') en Blade.
		// El prefijo 'feature:' distingue estos checks de los gates de autorización normales.
		Gate::before(function ($user, string $ability) {
			if (str_starts_with($ability, 'feature:')) {
				$featureKey = substr($ability, 8); // quitar 'feature:'
				return app(FeatureGate::class)->has($featureKey) ?: null;
				// null = deferir a otros gates si no se reconoce el feature
			}
			return null; // no interceptar gates normales
		});
	}

	public function register()
	{
		// Singleton: una sola query por request para obtener el rubro del tenant.
		// Uso: app(TenantContextService::class)->isRestaurant()
		$this->app->singleton(TenantContextService::class);
		$this->app->singleton(ItemVariantService::class);
		$this->app->singleton(ReplicaConnectionManager::class);
		$this->app->singleton(FeatureGate::class);
	}
}
