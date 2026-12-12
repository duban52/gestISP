<?php

namespace App\Models;

use App\Billing\Concerns\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Configuracion DIAN de una empresa.
 *
 * ARRANCA EN PRUEBAS
 * ------------------
 * `environment_code` nace en '2' (pruebas). Nadie emite en produccion
 * por accidente: pasar a produccion es un acto deliberado, y ademas
 * exige que la habilitacion este aprobada (`enabled_at`).
 *
 * EL PIN VA CIFRADO
 * -----------------
 * Entra en el calculo del codigo de seguridad del software. Con el y
 * el certificado se puede firmar en nombre del contribuyente, asi que
 * un volcado de la base no puede ser suficiente para hacerlo.
 */
class DianConfiguration extends Model
{
    // Cambiar el identificador del software, el PIN o el ambiente
    // cambia lo que la empresa le presenta a la DIAN.
    use Auditable;

    /** Catalogo TipoAmbiente. */
    public const PRODUCCION = '1';
    public const PRUEBAS = '2';

    protected $fillable = [
        'company_id', 'environment_code', 'software_id', 'software_pin',
        'test_set_id', 'test_set_zip_key', 'test_set_sent_at',
        'endpoint_override', 'enabled_at',
    ];

    protected $casts = [
        // Cifrado con la clave de la aplicacion.
        'software_pin' => 'encrypted',
        'enabled_at' => 'datetime',
        'test_set_sent_at' => 'datetime',
    ];

    protected $attributes = [
        'environment_code' => self::PRUEBAS,
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * ¿Esta empresa puede emitir en produccion?
     *
     * Hacen falta las DOS cosas: estar en ambiente de produccion y
     * tener la habilitacion aprobada. Solo el ambiente no basta —
     * alguien podria cambiarlo sin haber pasado el set de pruebas.
     *
     * Es la tercera condicion que ElectronicInvoicingDecider tenia
     * marcada como pendiente desde la fase 9.
     */
    public function estaEnProduccion(): bool
    {
        return $this->environment_code === self::PRODUCCION
            && $this->enabled_at !== null;
    }

    /**
     * ¿La empresa está haciendo el set de pruebas?
     *
     * Mientras tanto la DIAN solo le acepta documentos por el set
     * (`SendTestSetAsync` con el TestSetId). Uno suelto por
     * `SendBillSync` vuelve rechazado con FAJ44a («NIT no autorizado a
     * facturar electrónicamente») y queda cerrado para siempre: el
     * documento que hacía falta para el set se pierde.
     *
     * NO BASTA CON MIRAR LA CONFIGURACIÓN: hay empresas que la DIAN ya
     * habilitó sin que aquí se marcara `enabled_at`, con la misma
     * configuración que una que empieza, y que emiten sueltas sin
     * problema. Lo que las distingue es que la DIAN YA les aceptó algo.
     * Lo aceptado por el set también cuenta: aprobado el set, la DIAN ya
     * le recibe facturas sueltas en pruebas (`dian:estado-set` marca
     * esos documentos como aceptados).
     *
     * ponytail: un set que exija varios documentos se da por superado al
     * primero aceptado; mirar el estado real del set si llega a pasar.
     */
    public function enHabilitacion(): bool
    {
        return $this->environment_code === self::PRUEBAS
            && filled($this->test_set_id)
            && $this->enabled_at === null
            && !ElectronicDocument::withoutGlobalScopes()
                ->where('company_id', $this->company_id)
                ->where('status', ElectronicDocument::ACEPTADO)
                ->exists();
    }

    public function ambienteLegible(): string
    {
        return $this->environment_code === self::PRODUCCION ? 'Producción' : 'Pruebas';
    }
}
