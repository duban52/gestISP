<?php

namespace App\Http\Controllers;

use App\Exports\TechnicalOrdersExport;
use App\Models\Contract;
use App\Models\Inventory;
use App\Models\Material;
use App\Models\NapBox;
use App\Models\NapPort;
use App\Models\TechnicalOrder;
use App\Models\User;
use App\Billing\Enums\ContractStatus;
use App\Billing\Services\ContractStatusFromOrder;
use App\Models\TechnicalOrderType;
use App\Models\Warehouse;
use App\Notifications\TechnicalOrderAssignedTechnician;
use App\Notifications\TechnicalOrderCreatedClient;
use App\Notifications\TechnicalOrderFinishedClient;
use App\Notifications\TechnicalOrderRejectedTechnician;
use App\Reports\Support\OrderDetailMap;
use App\Services\Audit\AuditLogger;
use App\Services\NapFinder;
use App\Services\OdnManager;
use App\Support\Geolocation;
use App\Support\PdfBranding;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use App\Tenancy\CurrentContext;

/**
 * Controlador de Órdenes Técnicas
 *
 * Gestiona el ciclo de vida completo de los trabajos de campo:
 *
 *   Pendiente → Asignada → Prefinalizada → Cerrada
 *                  ↓             ↓
 *              Rechazada     Pendiente (devuelta por supervisor)
 *
 * Flujo:
 * 1. Oficina crea la orden desde el contrato (store) o el sistema la
 *    genera automáticamente (ej: reconexión al registrar un pago).
 * 2. Oficina asigna un técnico (update) → estado "Asignada".
 * 3. El técnico la ve en "Mis órdenes" (myTechnicalOrders), la ejecuta
 *    y la procesa (processOrder): reporta observaciones, solución,
 *    evidencia fotográfica y material usado — que se descuenta de SU
 *    almacén personal (cada técnico tiene un Warehouse con user_id).
 *    El estado pasa a "Prefinalizada". El técnico también puede
 *    rechazarla (orderReject).
 * 4. Un supervisor la verifica (orderVerification →
 *    verificationOrderProcess): la cierra (y actualiza el estado del
 *    contrato según el detalle de la orden) o la DEVUELVE al técnico
 *    que la ejecutó, que vuelve a verla en "Mis órdenes" con el motivo
 *    y recibe aviso por correo y WhatsApp.
 */
class TechnicalOrderController extends Controller
{
    /**
     * Constructor: protege las rutas con autenticación y permisos.
     */
    public function __construct()
    {
        $this->middleware('auth');
        $this->middleware('check.permission:technicals_orders.index')->only('index');
        $this->middleware('check.permission:technicals_orders.create')->only('create');
        $this->middleware('check.permission:technicals_orders.store')->only('store');
        $this->middleware('check.permission:technicals_orders.edit')->only('edit');
        $this->middleware('check.permission:technicals_orders.update')->only('update');
        $this->middleware('check.permission:technicals_orders.destroy')->only('destroy');
        $this->middleware('check.permission:technicals_orders.my_technical_orders')->only('myTechnicalOrders');
        $this->middleware('check.permission:technicals_orders.getSerialNumbers')->only('getSerialNumbers');
        $this->middleware('check.permission:technicals_orders.verification')->only('orderVerification');
        $this->middleware('check.permission:technicals_orders.process')->only('processOrder');
        $this->middleware('check.permission:technical_order.verification_process')->only('verificationOrderProcess');
        $this->middleware('check.permission:technical_orders.reject')->only('orderReject');
        // Permiso APARTE: una orden administrativa puede forzar
        // cualquier estado de un contrato, incluida la baja. No es lo
        // mismo que crear una orden de campo.
        $this->middleware('check.permission:contracts.status')->only('storeAdministrative');
    }

    /**
     * Listado de órdenes técnicas de la sucursal con filtros.
     *
     * COMPORTAMIENTO POR DEFECTO: sin filtros se muestran solo las
     * órdenes ACTIVAS (todo excepto "Cerrada"). Las cerradas crecen
     * sin límite con los años; para consultarlas se usa el filtro de
     * estado o el rango de fechas. Así el tablero operativo siempre
     * muestra el trabajo en curso sin ocultar órdenes viejas pendientes.
     *
     * La tabla usa DataTables del lado del cliente, por eso se retorna
     * la colección completa filtrada (no paginada). Las relaciones se
     * precargan con with() para evitar consultas N+1.
     */
    public function index(Request $request): View
    {
        $branchIds = app(CurrentContext::class)->branchIds();

        // Técnicos del alcance (para el modal de asignación)
        $users = User::whereHas('branches', function ($query) use ($branchIds) {
            $query->whereIn('branch_id', $branchIds);
        })->get();

        $query = TechnicalOrder::whereIn('branch_id', $branchIds);

        // Búsqueda por campo (lista blanca — evita usar columnas
        // arbitrarias del request como nombre de columna SQL)
        if ($request->filled('filter_field') && $request->filled('filter_value')) {
            $field = $request->filter_field;
            $value = $request->filter_value;

            switch ($field) {
                // Columnas directas de la tabla
                case 'type':
                case 'detail':
                case 'status':
                    $query->where($field, 'like', "%{$value}%");
                    break;

                // Nombre del técnico asignado (vía relación)
                case 'assigned_user':
                    $query->whereHas('assignedUser', function ($q) use ($value) {
                        $q->where('name', 'like', "%{$value}%");
                    });
                    break;

                // Cliente del contrato (vía relación anidada)
                case 'client':
                    $query->whereHas('contract.client', function ($q) use ($value) {
                        $q->where('name', 'like', "%{$value}%")
                            ->orWhere('last_name', 'like', "%{$value}%")
                            ->orWhere('identity_number', 'like', "%{$value}%");
                    });
                    break;
            }
        }

        // Rango de fechas de creación
        if ($request->filled('start_date') && $request->filled('end_date')) {
            $query->whereBetween('created_at', [$request->start_date, $request->end_date]);
        }

        // Sin filtros explícitos → solo órdenes activas (no cerradas)
        $showingActiveOnly = !$request->filled('filter_field') && !$request->filled('start_date');

        if ($showingActiveOnly) {
            $query->where('status', '!=', 'Cerrada');
        }

        $technical_orders = $query
            ->with(['contract.client', 'assignedUser', 'createdBy', 'branch'])
            ->orderByDesc('created_at')
            ->get();

        return view('gestisp.technicals_orders.index', compact(
            'technical_orders', 'users', 'showingActiveOnly'
        ));
    }

    /**
     * Listado de órdenes Prefinalizadas pendientes de verificación
     * por un supervisor.
     */
    public function orderVerification(): View
    {
        $branchIds = app(CurrentContext::class)->branchIds();

        $users = User::whereHas('branches', function ($query) use ($branchIds) {
            $query->whereIn('branch_id', $branchIds);
        })->get();

        $technical_orders = TechnicalOrder::whereIn('branch_id', $branchIds)
            ->where('status', 'Prefinalizada')
            // contract.ont: la potencia para el control de calidad, de
            // una vez y no una consulta por modal.
            ->with(['contract.client', 'contract.ont', 'assignedUser', 'materials.material'])
            ->orderByDesc('created_at')
            ->get();

        return view('gestisp.technicals_orders.verification_orders', compact('technical_orders', 'users'));
    }

    /**
     * Procesa la verificación de una orden Prefinalizada.
     *
     * Dos acciones posibles según el botón pulsado:
     * - close_order: cierra la orden, registra la verificación y
     *   actualiza el estado del contrato según el detalle:
     *     · Instalación/Reconexión → contrato "Activo"
     *     · Corte/Suspensión temporal → contrato "Suspendido"
     * - reject_order: devuelve la orden AL TÉCNICO que la ejecutó para
     *   que la corrija, con el motivo y avisándole; ver
     *   returnOrderToTechnician().
     */
    public function verificationOrderProcess(Request $request, TechnicalOrder $technicalOrder): RedirectResponse
    {
        $request->validate([
            'verification_comment' => 'required|string',
        ]);

        $user = auth()->user();

        if ($request->has('close_order')) {
            $technicalOrder->update(['status' => 'Cerrada']);

            // Registrar la verificación (trazabilidad del cierre)
            $technicalOrder->verifications()->create([
                'verified_by' => $user->id,
                'status'      => 'Cerrada',
                'comments'    => $request->input('verification_comment'),
            ]);

            // EL ESTADO DEL CONTRATO, SEGÚN LO QUE SE HIZO.
            //
            // Esto comparaba LITERALES contra una lista escrita a mano,
            // así que «Instalación de servicio» —con tilde, que es como
            // la escribe media aplicación— no activaba nada: la orden
            // se cerraba y el contrato se quedaba en «Por Instalar».
            // `ContractStatusFromOrder` normaliza el detalle con el
            // mismo `OrderDetailMap` que usan los informes, y es donde
            // se añadió que un RETIRO deja el contrato en «Retirado».
            $estados = app(ContractStatusFromOrder::class);
            $estados->aplicar($technicalOrder->fresh('contract'));

            // Avisar al cliente que su servicio quedó resuelto
            $technicalOrder->loadMissing('contract.client', 'branch');
            optional($technicalOrder->contract?->client)
                ->notify(new TechnicalOrderFinishedClient($technicalOrder));

            [$clave, $mensaje] = $this->avisoDeLaBaja(
                $estados->ultimoParte(),
                'La orden ha sido cerrada exitosamente.',
            );

            return redirect()->route('technicals_orders.verification')->with($clave, $mensaje);
        }

        if ($request->has('reject_order')) {
            return $this->returnOrderToTechnician(
                $technicalOrder,
                $request->input('verification_comment'),
            );
        }

        return redirect()->route('technicals_orders.verification')
            ->with('error', 'No se seleccionó ninguna acción.');
    }

    /**
     * El supervisor devuelve la orden al técnico que la ejecutó.
     *
     * ANTES NO LLEGABA A NADIE
     * ------------------------
     * La orden pasaba a "Pendiente", y "Mis Órdenes" solo lista las
     * que están "Asignada": desaparecía de la bandeja del técnico sin
     * que nadie le dijera que su trabajo se había devuelto ni por qué.
     * Se quedaba esperando a que alguien de oficina se acordara de
     * reasignarla.
     *
     * Ahora vuelve a "Asignada" con el MISMO técnico, que es quien
     * sabe qué hizo y quién puede corregirlo, y se le avisa por correo
     * y WhatsApp con el motivo. Si la orden no tiene técnico —una
     * reasignación a medias, o un cierre hecho desde oficina— cae a
     * "Pendiente" como antes: mandarla a "Asignada" sin nadie asignado
     * la escondería de todas las bandejas.
     *
     * La ubicación del primer cierre NO se toca: ver closingLocationData().
     */
    private function returnOrderToTechnician(TechnicalOrder $technicalOrder, string $reason): RedirectResponse
    {
        $tecnico = $technicalOrder->assignedUser;

        $technicalOrder->update([
            'status' => $tecnico ? 'Asignada' : 'Pendiente',
        ]);

        // El estado de la verificación sigue siendo "Pendiente": es lo
        // que admite la columna y significa lo mismo, que el trabajo
        // vuelve a estar por hacer.
        $technicalOrder->verifications()->create([
            'verified_by' => auth()->id(),
            'status'      => 'Pendiente',
            'comments'    => $reason,
        ]);

        if ($tecnico) {
            $technicalOrder->loadMissing('contract.client', 'branch');
            $tecnico->notify(new TechnicalOrderRejectedTechnician($technicalOrder, $reason));
        }

        app(AuditLogger::class)->action(
            'technical_orders.returned',
            sprintf(
                'Devolvió la orden N.º %d a %s para corregir: %s',
                $technicalOrder->id,
                $tecnico ? trim($tecnico->name . ' ' . $tecnico->last_name) : 'la bandeja de oficina',
                $reason,
            ),
            [
                'orden' => $technicalOrder->id,
                'contrato' => $technicalOrder->contract?->numero_visible,
                'tecnico' => $tecnico?->id,
                'motivo' => $reason,
            ],
            $technicalOrder,
            'ordenes',
        );

        return redirect()->route('technicals_orders.verification')->with(
            'warning',
            $tecnico
                ? 'La orden se devolvió a ' . trim($tecnico->name . ' ' . $tecnico->last_name) . ' para que la corrija. Ya se le avisó.'
                : 'La orden quedó pendiente. No tenía técnico asignado, así que hay que asignarla de nuevo.',
        );
    }

    /**
     * El técnico rechaza una orden asignada (no puede ejecutarla).
     * Queda en estado "Rechazada" con el motivo, visible para que
     * oficina la reasigne o gestione.
     */
    public function orderReject(TechnicalOrder $technicalOrder, Request $request): RedirectResponse
    {
        $request->validate([
            'reason' => 'required|string',
        ]);

        $technicalOrder->update([
            'status'           => 'Rechazada',
            'rejection_reason' => $request->input('reason'),
        ]);

        return redirect()->route('technicals_orders.my_technical_orders')
            ->with('success', 'La orden ha sido rechazada.');
    }

    /**
     * Formulario de creación de orden desde un contrato.
     */
    public function create(Contract $contract): View
    {
        // Los tipos y detalles salen del catálogo, no de una lista
        // escrita en la plantilla: lo que se cree en «Gestión del
        // sistema» tiene que aparecer aquí sin tocar código.
        return view('gestisp.technicals_orders.create', [
            'contract' => $contract,
            'tipos' => TechnicalOrderType::catalogo(),
        ]);
    }

    /**
     * Crea una orden técnica para un contrato.
     *
     * Regla de negocio: un contrato solo puede tener UNA orden en
     * curso (estado distinto de "Cerrada") a la vez.
     */

    /**
     * Orden ADMINISTRATIVA: un cambio de estado, con constancia.
     *
     * POR QUÉ SE CREA Y SE CIERRA EN EL MISMO PASO
     * --------------------------------------------
     * Porque no hay trabajo de campo que esperar. Pasarla por el ciclo
     * de asignar → procesar → verificar obligaría a mandar a un técnico
     * a «ejecutar» un cambio de papeles, y una orden abierta bloquea la
     * creación de otras para ese contrato.
     *
     * Eso quita el doble control que sí tienen las de campo —quien la
     * crea es quien la aprueba—, y a cambio se exige permiso propio y
     * queda en la trazabilidad global con quién, cuándo, de qué estado a
     * cuál y por qué.
     *
     * POR QUÉ ADMITE CUALQUIER ESTADO
     * -------------------------------
     * Es lo que la deja abierta a lo que haga falta mañana sin volver a
     * tocar código: corregir un contrato mal puesto, registrar una baja,
     * anular uno que nunca tomó el servicio. El motivo es obligatorio
     * justamente porque el abanico es amplio.
     */
    public function storeAdministrative(Request $request, ContractStatusFromOrder $estados): RedirectResponse
    {
        $validated = $request->validate([
            'contract_id' => 'required|exists:contracts,id',
            // Contra el CATÁLOGO y no contra el enum: los estados se
            // configuran, y uno nuevo («Exonerado») no tiene caso en el
            // enum. Solo los activos: un estado desactivado existe para
            // que el histórico se siga entendiendo, no para asignarlo.
            'target_contract_status' => [
                'required',
                Rule::exists('contract_statuses', 'name')->where('active', true),
            ],
            // Obligatorio: es lo único que explicará el cambio dentro de
            // seis meses, cuando nadie recuerde por qué ese contrato
            // quedó anulado.
            'initial_comment' => 'required|string|max:1000',
        ], [
            'target_contract_status.required' => 'Indique a qué estado se lleva el contrato.',
            'target_contract_status.exists' => 'Ese estado no existe en el catálogo o está desactivado.',
            'initial_comment.required' => 'Explique por qué se cambia el estado. Es lo que quedará en el historial.',
        ]);

        $contrato = Contract::findOrFail($validated['contract_id']);

        abort_unless(
            app(CurrentContext::class)->permiteSucursal($contrato->branch_id),
            403,
            'Ese contrato pertenece a otra sucursal.',
        );

        $anterior = $contrato->status;
        $nuevo = $validated['target_contract_status'];

        if ($anterior === $nuevo) {
            return back()->with('error', 'El contrato ya está en «' . $nuevo . '».');
        }

        $orden = $estados->ordenAdministrativa($contrato, $nuevo, $validated['initial_comment'], Auth::id());

        app(AuditLogger::class)->action(
            'contracts.status_changed',
            sprintf(
                'Cambió el estado del contrato %s de «%s» a «%s» por orden administrativa: %s',
                $contrato->numero_visible ?? $contrato->id,
                $anterior,
                $nuevo,
                $validated['initial_comment'],
            ),
            [
                'contrato' => $contrato->id,
                'orden' => $orden->id,
                'estado_anterior' => $anterior,
                'estado_nuevo' => $nuevo,
                'motivo' => $validated['initial_comment'],
            ],
            $contrato,
            'contratos',
        );

        $aviso = ContractStatus::esFinal($nuevo)
            ? 'El contrato quedó en «' . $nuevo . '». Ya no se le generarán más facturas.'
            : 'El contrato quedó en «' . $nuevo . '».';

        [$clave, $mensaje] = $this->avisoDeLaBaja($estados->ultimoParte(), $aviso);

        return redirect()->route('contracts.show', $contrato->id)->with($clave, $mensaje);
    }


    /**
     * Convierte el parte de la baja en el mensaje para el usuario.
     *
     * LO PENDIENTE MANDA SOBRE LO HECHO. Si la OLT estaba caída, hay una
     * ONT provisionada que alguien tiene que borrar; enterrarlo dentro
     * de un «cerrada correctamente» en verde es la forma segura de que
     * nadie lo haga.
     *
     * @param  array{hechos: string[], pendientes: string[]}|null  $parte
     * @return array{0: string, 1: string} clave de sesión y texto
     */
    private function avisoDeLaBaja(?array $parte, string $exito): array
    {
        if (!$parte || ($parte['hechos'] === [] && $parte['pendientes'] === [])) {
            return ['success', $exito];
        }

        if ($parte['pendientes'] !== []) {
            return ['warning', $exito . ' Pero quedó algo sin terminar: '
                . implode('; ', $parte['pendientes']) . '.'];
        }

        return ['success', $exito . ' Además ' . implode(', ', $parte['hechos']) . '.'];
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'contract_id'     => 'required|exists:contracts,id',
            'order_type'      => 'required|string|max:100',
            'order_detail'    => 'required|string|max:255',
            'initial_comment' => 'nullable|string',
        ]);

        // UN TRASLADO LLEVA LA DIRECCIÓN NUEVA.
        //
        // El técnico va a donde diga el contrato: si se pidiera el
        // traslado sin la dirección nueva, la orden lo mandaría a la casa
        // de la que el cliente se fue. El punto en el mapa es opcional,
        // como en el alta.
        $traslado = OrderDetailMap::clave($validated['order_detail']) === 'traslado de servicio'
            ? $request->validate([
                'department' => 'required|string|max:100',
                'municipality' => 'required|string|max:100',
                'neighborhood' => 'required|string|max:255',
                'address' => 'required|string|max:255',
                'latitude' => 'nullable|numeric|between:-90,90|required_with:longitude',
                'longitude' => 'nullable|numeric|between:-180,180|required_with:latitude',
                'location_source' => 'nullable|string|in:mapa,dispositivo',
            ], [
                'department.required' => 'Un traslado necesita el departamento de la dirección nueva.',
                'municipality.required' => 'Un traslado necesita el municipio de la dirección nueva.',
                'neighborhood.required' => 'Un traslado necesita el barrio o la vereda de la dirección nueva.',
                'address.required' => 'Un traslado necesita la dirección nueva: sin ella el técnico iría a la casa anterior.',
            ])
            : null;

        try {
            // Bloquear si ya hay una orden en curso para el contrato
            $existingOrder = TechnicalOrder::where('contract_id', $validated['contract_id'])
                ->where('status', '!=', 'Cerrada')
                ->exists();

            if ($existingOrder) {
                return redirect()->route('contracts.show', $validated['contract_id'])
                    ->with('error', 'Ya existe una orden técnica en curso para este contrato.');
            }

            // La orden hereda la sucursal DEL CONTRATO: es para ese
            // servicio y no puede estar en otra sede. Se carga aqui
            // porque este metodo solo recibe el id, no el modelo.
            $contrato = Contract::findOrFail($validated['contract_id']);

            $order = DB::transaction(function () use ($contrato, $validated, $traslado) {
                $comentario = $validated['initial_comment'] ?? null;

                if ($traslado) {
                    $comentario = $this->trasladarDireccion($contrato, $traslado, $comentario);
                }

                return TechnicalOrder::create([
                    'contract_id'     => $validated['contract_id'],
                    'branch_id'       => $contrato->branch_id,
                    'created_by'      => Auth::id(),
                    'type'            => $validated['order_type'],
                    'detail'          => $validated['order_detail'],
                    // La columna no admite nulos y el formulario manda el
                    // comentario vacío como null: sin esto, crear una orden
                    // sin comentario fallaba.
                    'initial_comment' => $comentario ?? '',
                    'status'          => 'Pendiente',
                ]);
            });

            // Avisar al cliente que recibimos su solicitud de servicio
            $order->loadMissing('contract.client', 'branch');
            optional($order->contract?->client)->notify(new TechnicalOrderCreatedClient($order));

            return redirect()->route('contracts.show', $validated['contract_id'])
                ->with('success', 'La orden técnica se ha creado correctamente.');

        } catch (\Exception $e) {
            Log::error('Error al crear orden técnica: ' . $e->getMessage());

            return redirect()->route('contracts.show', $validated['contract_id'])
                ->with('error', 'Hubo un error al crear la orden técnica: ' . $e->getMessage());
        }
    }

    /**
     * Pone el contrato en la dirección nueva de un traslado.
     *
     * Devuelve el comentario de la orden con el cambio anotado: la
     * dirección anterior queda escrita ahí, que es donde la busca quien
     * revise el traslado. La trazabilidad del contrato guarda además el
     * antes y el después campo por campo.
     *
     * El punto viejo en el mapa ya no sirve: se reemplaza por el nuevo
     * si se marcó, y si no se quita. Un punto en la casa anterior haría
     * que el cierre en la casa nueva pareciera sospechoso.
     *
     * @param  array<string, mixed>  $nueva  lo validado en store()
     */
    private function trasladarDireccion(Contract $contrato, array $nueva, ?string $comentario): string
    {
        $describir = fn (Contract $c) => collect([$c->address, $c->neighborhood, $c->municipality, $c->department])
            ->filter(fn ($v) => filled($v) && $v !== 'N/A')
            ->implode(', ') ?: 'sin dirección registrada';

        $anterior = $describir($contrato);

        $contrato->update([
            'department' => $nueva['department'],
            'municipality' => $nueva['municipality'],
            'neighborhood' => $nueva['neighborhood'],
            'address' => $nueva['address'],
        ]);

        $geolocator = app(\App\Services\ContractGeolocator::class);

        if (filled($nueva['latitude'] ?? null)) {
            $geolocator->locate(
                $contrato,
                (float) $nueva['latitude'],
                (float) $nueva['longitude'],
                $nueva['location_source'] ?? Contract::LOCATION_SOURCE_MAP,
            );
        } else {
            $geolocator->clear($contrato);
        }

        return trim(($comentario ? $comentario . "\n\n" : '')
            . 'Traslado a: ' . $describir($contrato->fresh()) . '. Dirección anterior: ' . $anterior . '.');
    }

    /**
     * "Mis órdenes": listado de órdenes asignadas al técnico
     * autenticado, junto con los materiales disponibles en su
     * almacén personal para reportar al procesar.
     */
    public function myTechnicalOrders(): View
    {
        $materials = $this->getTechnicianMaterials(Auth::id());

        // Abrir esta bandeja cuenta como "ver" las órdenes: se
        // marcan leídas las notificaciones de asignación y las de
        // devolución, con lo que el contador rojo del menú se pone
        // en cero. Las dos aparecen aquí, así que las dos se dan por
        // vistas; si solo se marcara una, el contador se quedaría
        // encendido para siempre.
        Auth::user()->unreadNotifications()
            ->whereIn('type', [
                TechnicalOrderAssignedTechnician::class,
                TechnicalOrderRejectedTechnician::class,
            ])
            ->update(['read_at' => now()]);

        $technical_orders = TechnicalOrder::whereIn('branch_id', app(CurrentContext::class)->branchIds())
            ->where('user_assigned', Auth::id())
            ->where('status', 'Asignada')
            // Las verificaciones dicen si la orden viene devuelta y por
            // qué; sin precargarlas serían dos consultas por fila.
            ->with('contract.client', 'verifications')
            ->orderByDesc('created_at')
            ->get();

        return view('gestisp.technicals_orders.my_technical_orders', compact('technical_orders', 'materials'));
    }

    /**
     * API JSON: seriales disponibles de un material en el almacén
     * personal de QUIEN LLAMA.
     *
     * OJO: el formulario de procesar orden NO usa esto. Los seriales
     * van incrustados en las `<option>` (`data-serials`) desde
     * `getTechnicianMaterials()`, que resuelve el almacén del técnico
     * ASIGNADO. Este endpoint no recibe la orden, así que no puede
     * saber de qué técnico se trata: sirve el almacén del usuario de la
     * sesión y nada más. Si algún día vuelve a usarse desde el
     * formulario, tiene que recibir la orden.
     */
    public function getSerialNumbers($materialId): JsonResponse
    {
        $warehouse = Warehouse::where('user_id', Auth::id())->oldest('id')->first();

        if (!$warehouse) {
            return response()->json([]);
        }

        $serialNumbers = Inventory::where('warehouse_id', $warehouse->id)
            ->where('material_id', $materialId)
            ->whereNotNull('serial_number')
            ->pluck('serial_number');

        return response()->json($serialNumbers);
    }

    /**
     * El técnico procesa (ejecuta) una orden asignada.
     *
     * Corre en transacción: si algo falla (stock insuficiente,
     * inventario inexistente) se revierte todo.
     *
     * Flujo:
     * 1. Guardar el reporte del técnico (observaciones, solución,
     *    evidencia fotográfica) y pasar a "Prefinalizada".
     * 2. Descontar cada material reportado del almacén personal:
     *    - Equipos: cantidad obligatoria 1, se elimina la fila del
     *      serial del inventario.
     *    - Consumibles: se decrementa la cantidad.
     * 3. Si se instaló un equipo con serial, actualizar el cpe_sn
     *    del contrato con ESE serial.
     */
    public function processOrder(Request $request, $id): RedirectResponse
    {
        // La orden se busca ANTES de validar porque dos reglas dependen
        // de lo que ya tenga guardado (la firma).
        $technicalOrder = TechnicalOrder::findOrFail($id);

        // La validación va FUERA del try/catch: así los errores de
        // campo se muestran en el formulario (errors bag) en vez de
        // acabar convertidos en un mensaje genérico por el catch.
        $request->validate([
            'observations_technical' => 'required|string',
            'client_observation'     => 'required|string',
            'solution'               => 'required|string',
            'material_id'            => 'nullable|array',
            'quantity'               => 'nullable|array',
            'serial_number'          => 'nullable|array',
            // LAS FOTOS TIENEN QUE SER FOTOS.
            //
            // Esto era `nullable|array` y nada más: no se miraba qué
            // era cada archivo. Se guardan en el disco PÚBLICO —se
            // sirven desde /storage— y Laravel les pone la extensión
            // según su contenido, así que un .php subido como «foto»
            // quedaba como .php en una carpeta que el servidor web
            // sirve. `mimes` comprueba el contenido real, no el nombre.
            //
            // 10 MB por foto y 10 fotos: el navegador ya las reduce
            // antes de enviarlas (order_process.js), esto es la red
            // para cuando no pudo.
            'images'                 => 'nullable|array|max:10',
            'images.*'               => 'file|mimes:jpg,jpeg,png,webp,heic,heif|max:10240',
            // Obligatoria la primera vez. En una orden devuelta ya está
            // guardada la firma de cuando el cliente estaba delante:
            // exigirla otra vez dejaría al técnico sin poder corregir un
            // texto desde la oficina, o —peor— le empujaría a firmar él
            // mismo, que es justo lo que la firma debía evitar.
            'client_signature'       => [$technicalOrder->client_signature ? 'nullable' : 'required', 'string'],
            // Ubicación del cierre. NO es obligatoria: el navegador
            // puede denegar el permiso, el equipo puede no tener GPS o
            // el sitio puede no tener señal, y ninguna de esas cosas
            // puede impedirle al técnico cerrar un trabajo ya hecho.
            // Cuando falta se guarda el motivo, que es lo que permite
            // distinguir "no se pudo" de "no se quiso".
            'closing_latitude'       => 'nullable|numeric|between:-90,90|required_with:closing_longitude',
            'closing_longitude'      => 'nullable|numeric|between:-180,180|required_with:closing_latitude',
            'closing_accuracy_m'     => 'nullable|integer|min:0|max:100000',
            'closing_location_error' => 'nullable|string|max:150',
            // Traslado: la caja y el puerto donde queda el servicio.
            // Obligatorio salvo que se marque que la caja no esta
            // registrada, y entonces hay que explicar por que.
            'nap_port_id' => [
                Rule::requiredIf(fn () => $technicalOrder->asignaCajaNap() && !$request->boolean('nap_no_registrada')),
                'nullable',
                'exists:nap_ports,id',
            ],
            // Ubicación del predio: solo se ofrece en instalación y
            // traslado con el contrato sin ubicar (ver
            // TechnicalOrder::puedeUbicarElPredio). Se valida la FORMA
            // aquí; que la orden sea de las que corresponden se
            // comprueba contra la base al aplicarla.
            'ubicacion_predio' => 'nullable|in:no,cierre,mapa',
            'predio_latitude' => [
                Rule::requiredIf(fn () => $request->input('ubicacion_predio') === 'mapa'),
                'nullable', 'numeric', 'between:-90,90',
            ],
            'predio_longitude' => [
                Rule::requiredIf(fn () => $request->input('ubicacion_predio') === 'mapa'),
                'nullable', 'numeric', 'between:-180,180',
            ],
            'nap_no_registrada' => 'nullable|boolean',
            'nap_motivo' => [
                Rule::requiredIf(fn () => $technicalOrder->asignaCajaNap() && $request->boolean('nap_no_registrada')),
                'nullable', 'string', 'max:200',
            ],
        ], [
            'client_signature.required' => 'Falta la firma del cliente. Pídale que firme en pantalla antes de cerrar la orden.',
            'nap_port_id.required' => 'Indique en qué caja NAP y en qué puerto quedó conectado el servicio.',
            'nap_motivo.required' => 'Explique por qué no se pudo registrar la caja NAP.',
            'images.max' => 'Puede adjuntar como máximo 10 fotos por orden.',
            'images.*.mimes' => 'Solo se pueden adjuntar fotos (JPG, PNG, WEBP o HEIC).',
            'images.*.max' => 'Una de las fotos pesa más de 10 MB. Tómela con menos resolución o adjunte otra.',
            'predio_latitude.required' => 'Marque el punto de la vivienda sobre el mapa, o elija otra opción.',
            'predio_longitude.required' => 'Marque el punto de la vivienda sobre el mapa, o elija otra opción.',
        ]);

        // Materiales realmente reportados (se descartan las filas
        // vacías que pueda mandar el formulario).
        $reportedMaterials = array_filter(
            $request->input('material_id', []),
            fn ($materialId) => !empty($materialId)
        );

        // Regla de negocio: una instalación SIEMPRE consume material
        // (se instalan equipos, cable, conectores...). Sin material
        // reportado la orden no puede cerrarse: obliga al técnico a
        // registrar lo que dejó en sitio y mantiene el inventario al
        // día. Se valida en el servidor para que no dependa del JS.
        if ($this->requiresMaterial($technicalOrder) && count($reportedMaterials) === 0) {
            return redirect()->back()
                ->with('error', 'Esta orden de instalación requiere registrar el material y los equipos instalados. Agregue al menos un material antes de procesarla.')
                ->withInput();
        }

        try {
            DB::beginTransaction();

            // Almacén del TÉCNICO ASIGNADO del que sale el material.
            // Ver almacenElegido(): ni el de quien cierra la orden, ni
            // uno elegido a dedo entre los varios que pueda tener.
            $warehouse = $this->almacenElegido($technicalOrder, $request->input('warehouse_id'));

            if (!$warehouse) {
                $suyos = $this->almacenesDelTecnico($technicalOrder);

                throw new \Exception(
                    $suyos->isEmpty()
                        ? 'El técnico asignado a esta orden no tiene almacén propio. '
                            . 'Créele uno en Almacenes y asígneselo antes de procesarla.'
                        : 'Indique de cuál de los almacenes del técnico sale el material.'
                );
            }

            // ---- Reporte del técnico + evidencia fotográfica ----
            $orderData = array_merge([
                'observations_technical' => $request->input('observations_technical'),
                'client_observation'     => $request->input('client_observation'),
                'solution'               => $request->input('solution'),
                'status'                 => 'Prefinalizada',
            ], $this->closingLocationData($request, $technicalOrder));

            if ($request->hasFile('images')) {
                $imagePaths = [];

                foreach ($request->file('images') as $image) {
                    $path         = $image->store('technical_orders/images', 'public');
                    $imagePaths[] = 'storage/' . $path;
                }

                $orderData['images'] = json_encode($imagePaths);
            }

            // ---- Firma del cliente ----
            // Llega como Data URL PNG (base64) desde el pad táctil. Se
            // decodifica y se guarda como imagen, igual que la evidencia.
            $signaturePath = $this->storeSignature($request->input('client_signature'), $technicalOrder->id);

            if ($signaturePath) {
                $orderData['client_signature'] = $signaturePath;
            }

            $technicalOrder->update($orderData);

            // ---- ¿El técnico marcó que ahí está el predio? ----
            $this->ubicarElPredioSiLoPidio($request, $technicalOrder);

            // ---- Instalación o traslado: caja NAP donde queda ----
            $puertoLiberado = $this->reasignarPuertoNap($request, $technicalOrder);

            // ---- Materiales usados ----
            // Rastrear el serial del equipo instalado (si lo hay)
            // para actualizar el cpe_sn del contrato al final.
            $installedEquipmentSn = null;

            if ($request->has('material_id')) {
                foreach ($request->input('material_id') as $index => $materialId) {
                    if (empty($materialId)) {
                        continue; // Saltar filas vacías del formulario
                    }

                    $quantity     = $request->input('quantity')[$index];
                    $serialNumber = $request->input('serial_number')[$index] ?? null;

                    // Los equipos con serial se reportan de a una unidad
                    // (validar ANTES de tocar el inventario)
                    if ($serialNumber && $quantity != 1) {
                        throw new \Exception('Los equipos con número de serie solo pueden tener cantidad 1.');
                    }

                    // Buscar el inventario en el almacén del técnico
                    // (por serial exacto si es equipo)
                    $inventory = Inventory::where('warehouse_id', $warehouse->id)
                        ->where('material_id', $materialId)
                        ->when($serialNumber, function ($query) use ($serialNumber) {
                            return $query->where('serial_number', $serialNumber);
                        })
                        ->first();

                    if (!$inventory) {
                        throw new \Exception('No se encontró inventario para el material seleccionado.');
                    }

                    if ($inventory->quantity < $quantity) {
                        throw new \Exception("No hay suficiente stock para el material ID: {$materialId}");
                    }

                    // Registrar el material en la orden (trazabilidad)
                    $technicalOrder->materials()->create([
                        'material_id'   => $materialId,
                        'quantity'      => $quantity,
                        'serial_number' => $serialNumber,
                    ]);

                    // Descontar del inventario del técnico
                    if ($serialNumber) {
                        // Equipo: la fila del serial se elimina completa
                        $inventory->delete();
                        $installedEquipmentSn = $serialNumber;
                    } else {
                        // Consumible: decrementar la cantidad
                        $inventory->update([
                            'quantity' => $inventory->quantity - $quantity,
                        ]);
                    }
                }

                // Vincular el serial del equipo instalado al contrato.
                // CORRECCIÓN: antes se usaba la variable de la última
                // iteración del foreach — si el último material era un
                // consumible, el cpe_sn quedaba en null aunque sí se
                // hubiera instalado un equipo.
                if ($installedEquipmentSn) {
                    Contract::where('id', $technicalOrder->contract_id)
                        ->update(['cpe_sn' => $installedEquipmentSn]);
                }
            }

            DB::commit();

            $this->auditClosingLocation($technicalOrder->refresh());

            $respuesta = redirect()->route('technicals_orders.my_technical_orders')
                ->with('success', 'Orden procesada correctamente.');

            // El puerto viejo ya figura libre en el sistema, pero en la
            // caja sigue la acometida puesta. Si nadie va a quitarla,
            // el proximo cliente se encuentra el puerto con un pigtail
            // ajeno y hay que volver. El aviso sale al cerrar, que es
            // cuando el tecnico todavia esta en el sector.
            if ($puertoLiberado) {
                $respuesta->with('nap_liberar', $puertoLiberado);
            }

            return $respuesta;

        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Error al procesar orden técnica', [
                'order_id' => $id,
                'error'    => $e->getMessage(),
            ]);

            return redirect()->back()
                ->with('error', 'Error al procesar la orden: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * Detalle de una orden para su procesamiento por el técnico.
     * Incluye los materiales disponibles en su almacén personal.
     */
    public function show(TechnicalOrder $technicalOrder, NapFinder $napFinder): View
    {
        // LOS MISMOS ALMACENES QUE ACEPTARÁ processOrder. Si esta
        // pantalla enseñara la disponibilidad de otro, el técnico
        // elegiría material que al procesar no está donde se busca.
        $almacenes = $this->almacenesDelTecnico($technicalOrder);
        $warehouse = $almacenes->first();

        // Las existencias de CADA almacén, incrustadas en la página. No
        // por AJAX: el técnico no tiene permisos sobre los endpoints de
        // movimientos, y esa llamada ya falló una vez dejando la
        // disponibilidad en cero y disparando un falso «excede el stock».
        $existencias = $almacenes->mapWithKeys(
            fn ($almacen) => [$almacen->id => $this->materialesDe($almacen)],
        );

        // Ya en la forma que consume el modal. Se arma AQUÍ y no en la
        // plantilla: montar esta estructura dentro de un `@json` acaba
        // en una expresión que compila y revienta al renderizar, que es
        // una trampa conocida de Blade en este proyecto.
        $materialesPorAlmacen = $existencias->map(
            fn ($materiales) => $materiales->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'is_equipment' => (bool) $m->is_equipment,
                'unit' => $m->unit_of_measurement,
                'available' => (int) $m->total_quantity,
                'serials' => $m->serial_numbers,
            ])->values(),
        );

        $materials = $almacenes->isNotEmpty()
            ? $existencias[$almacenes->first()->id]
            : new Collection();

        // Si es una instalación, la vista exige registrar material
        // antes de permitir procesar la orden.
        $requiresMaterial = $this->requiresMaterial($technicalOrder);

        $technicalOrder->loadMissing(
            'contract.client',
            'contract.napPort.napBox',
            // Quién devolvió la orden y cuándo: la pantalla lo muestra
            // para que el técnico sepa a quién preguntarle.
            'verifications.verifiedByUser',
        );

        // Dónde conectar al cliente. Solo tiene sentido cuando hay que
        // tender la acometida —instalación o traslado—: en una avería
        // el cliente ya está conectado a una caja concreta y sugerirle
        // otra al técnico sería invitarlo a moverlo sin motivo.
        $napSuggestions = $this->needsNapSuggestion($technicalOrder)
            ? $napFinder->forContract($technicalOrder->contract)
            : collect();

        // Instalación o traslado: el técnico elige la caja entre TODAS
        // las de la sucursal. Las cercanas son solo la sugerencia (la
        // primera con cupo llega preseleccionada): la distancia es en
        // línea recta y en la calle puede no ser la buena.
        $napBoxes = $technicalOrder->asignaCajaNap()
            ? NapBox::deSucursal()->with(['ports.contract', 'zone'])->orderBy('code')->get()
            : collect();

        return view('gestisp.technicals_orders.show_and_process_order', compact(
            'technicalOrder', 'materials', 'warehouse', 'requiresMaterial',
            'napSuggestions', 'napBoxes', 'almacenes', 'materialesPorAlmacen'
        ));
    }

    /**
     * Mueve el servicio a su nueva caja NAP al cerrar un traslado.
     *
     * POR QUE AQUI Y NO EN LA OFICINA
     * -------------------------------
     * El unico que sabe en que caja y en que puerto quedo el cliente
     * es quien estuvo alli. Antes esta pantalla mostraba las cajas
     * cercanas como simple sugerencia y el puerto se registraba
     * despues, a mano, en la ficha del contrato: entre una cosa y otra
     * se perdia, y la ocupacion de las cajas dejaba de coincidir con
     * la realidad justo en las ordenes que la cambian.
     *
     * SE PERMITE CERRAR SIN CAJA, PERO NO EN SILENCIO
     * -----------------------------------------------
     * Si la caja no esta documentada en el sistema, el tecnico no
     * puede inventarsela y tampoco puede quedarse con la orden abierta
     * en mitad de la calle. Marca la casilla, explica por que, y eso
     * queda en la trazabilidad para que alguien la registre. Es el
     * mismo criterio que la ubicacion del cierre: distinguir "no se
     * pudo" de "no se hizo".
     *
     * EL PUERTO VIEJO SE LIBERA SOLO, PERO HAY QUE IR A DESCONECTARLO
     * ---------------------------------------------------------------
     * En el sistema la ocupacion no se guarda: se deduce de que
     * contrato apunta a cada puerto, asi que al mover el contrato el
     * puerto de origen queda libre sin que nadie lo libere. Lo que NO
     * se entera es la caja fisica: la acometida vieja sigue puesta y
     * el siguiente cliente se encuentra el puerto con un pigtail
     * ajeno. Por eso se devuelve cual era, para recordarselo al
     * tecnico antes de que se vaya del sector.
     *
     * @return array<string, mixed>|null  Datos del puerto que queda libre
     */
    private function reasignarPuertoNap(Request $request, TechnicalOrder $technicalOrder): ?array
    {
        if (!$technicalOrder->asignaCajaNap()) {
            return null;
        }

        $contrato = $technicalOrder->contract;

        if (!$contrato) {
            return null;
        }

        // Se toma ANTES de tocar nada: despues de reasignar, el
        // contrato ya apunta al puerto nuevo y el viejo es
        // irrecuperable desde aqui.
        $anterior = $this->datosDelPuerto($contrato->napPort);

        if ($request->boolean('nap_no_registrada')) {
            app(AuditLogger::class)->action(
                'naps.port_pending',
                sprintf(
                    'Cerro la orden del contrato %s SIN registrar la caja NAP: %s',
                    $contrato->numero_visible,
                    $request->input('nap_motivo'),
                ),
                [
                    'orden' => $technicalOrder->id,
                    'contrato' => $contrato->numero_visible,
                    'motivo' => $request->input('nap_motivo'),
                    'caja_anterior' => $contrato->napPort
                        ? $contrato->napPort->napBox->etiqueta . '/P' . $contrato->napPort->number
                        : null,
                ],
                $technicalOrder,
                'red',
            );

            // El cliente ya no esta en ese puerto aunque no sepamos
            // donde quedo. Dejarlo apuntando al viejo bloquearia ese
            // puerto para siempre: la caja diria que esta ocupado por
            // alguien que se mudo. Se suelta y se anota por que.
            if ($anterior) {
                app(OdnManager::class)->liberarPuerto($contrato);
            }

            return $anterior;
        }

        if (!$request->filled('nap_port_id')) {
            return null;
        }

        $puerto = NapPort::with('napBox.network')->findOrFail($request->input('nap_port_id'));

        // El puerto tiene que ser de la sucursal activa: un id que
        // llegue manipulado no puede mover un contrato a la caja de
        // otra sede.
        //
        // La sucursal de una caja NO esta en nap_boxes: cuelga de su
        // red optica (ver NapBox::scopeDeSucursal). Comprobarla contra
        // $napBox->branch_id daria null y rechazaria todo.
        if (! app(CurrentContext::class)->permiteSucursal($puerto->napBox?->network?->branch_id)) {
            throw new \RuntimeException('El puerto elegido no pertenece a esta sucursal.');
        }

        // asignarPuerto ya libera el anterior y lo deja anotado en la
        // trazabilidad, con el puerto de origen y el de destino.
        app(OdnManager::class)->asignarPuerto($contrato, $puerto);

        // Si el destino es el MISMO puerto no hay nada que desconectar:
        // pasa al confirmar una orden devuelta.
        return ($anterior && $anterior['id'] === $puerto->id) ? null : $anterior;
    }

    /**
     * Datos de un puerto para el aviso al tecnico.
     *
     * Se lleva la direccion de la caja: el aviso sale cuando el tecnico
     * ya cerro la orden y puede estar a varias cuadras, asi que decirle
     * solo "NAP-001 / P3" no le sirve de mucho.
     *
     * @return array<string, mixed>|null
     */
    private function datosDelPuerto(?NapPort $puerto): ?array
    {
        if (!$puerto) {
            return null;
        }

        $puerto->loadMissing('napBox');

        return [
            'id' => $puerto->id,
            'caja' => $puerto->napBox?->etiqueta,
            'puerto' => $puerto->number,
            'direccion' => $puerto->napBox?->address,
        ];
    }

    /**
     * ¿La orden obliga a reportar material para poder procesarse?
     *
     * Las instalaciones sí: siempre se instala equipo y cable. Se
     * detecta con OrderDetailMap para unificar las variantes del
     * detalle ("Instalacion de servicio" y "Instalación de servicio
     * (creación automática)" son la misma categoría).
     */
    private function requiresMaterial(TechnicalOrder $technicalOrder): bool
    {
        if (OrderDetailMap::clave($technicalOrder->detail) !== 'instalacion de servicio') {
            return false;
        }

        // Una orden DEVUELTA ya descontó su material la primera vez.
        // Volver a exigirlo obligaría al técnico a registrarlo otra vez
        // y sacaría del almacén unos equipos que ya están instalados en
        // casa del cliente: el inventario quedaría con dos ONT menos por
        // una sola instalación. Si de verdad usó material adicional al
        // corregir, puede agregarlo; lo que no se hace es exigirlo.
        return !$technicalOrder->materials()->exists();
    }

    /**
     * ¿A esta orden le sirve que le propongamos una caja NAP?
     *
     * Solo a las que estrenan acometida: instalación y traslado. Se usa
     * OrderDetailMap por lo mismo que arriba —el detalle llega con y
     * sin tilde y con sufijos— para no dejar fuera la orden automática
     * que genera el alta del contrato.
     */
    private function needsNapSuggestion(TechnicalOrder $technicalOrder): bool
    {
        return in_array(
            OrderDetailMap::clave($technicalOrder->detail),
            ['instalacion de servicio', 'traslado de servicio'],
            true,
        ) && (bool) $technicalOrder->contract?->isGeolocated();
    }

    /**
     * Campos de la ubicación del cierre, listos para guardar.
     *
     * MANDA EL PRIMER CIERRE
     * ----------------------
     * Si la orden ya traía ubicación, no se toca. Una orden devuelta se
     * corrige horas o días después, casi siempre desde la oficina o
     * desde otra casa: sobrescribir el punto cambiaría "se hizo en el
     * sitio del cliente" por "se cerró a nueve kilómetros" sin que
     * nadie hiciera nada mal. El dato que prueba que el trabajo se hizo
     * en sitio es el de la PRIMERA vez.
     *
     * Un punto inservible —el (0, 0) del Atlántico que devuelven
     * algunos dispositivos cuando responden sin haber fijado posición—
     * se descarta y se anota como fallo. Guardarlo sería peor que no
     * tener nada: pondría todas las órdenes a diez mil kilómetros del
     * cliente y dejaría el indicador en rojo permanente, que es la
     * forma más rápida de que nadie vuelva a mirarlo.
     *
     * @return array<string, mixed>
     */
    /**
     * Guarda la ubicación del cierre como la del predio, si el técnico
     * lo pidió.
     *
     * CUÁNDO SE OFRECE
     * ----------------
     * Solo en instalación y traslado, y solo si el contrato no tiene
     * punto (ver TechnicalOrder::puedeUbicarElPredio). En esos dos
     * trabajos el técnico está en la vivienda del cliente, y es la
     * única ocasión en que alguien está allí con un teléfono capaz de
     * dar coordenadas.
     *
     * POR QUÉ SE VUELVE A COMPROBAR TODO AQUÍ
     * ---------------------------------------
     * La casilla la pinta la vista solo cuando procede, pero una
     * casilla es un dato del navegador: llega marcada si alguien la
     * marca, y también si alguien la inventa. Las condiciones se
     * comprueban de nuevo contra la base, porque las consecuencias no
     * son visibles — un punto equivocado se usa para sugerir la caja
     * NAP más cercana y para verificar que las órdenes se cierran
     * donde está el servicio, y las dos cosas empiezan a mentir sin
     * que nadie lo note.
     *
     * NO PISA UNA UBICACIÓN QUE YA EXISTA. Si entre que se abrió la
     * pantalla y se cerró la orden alguien ubicó el contrato a mano
     * sobre el mapa, gana ese punto: lo puso una persona mirando, no
     * un GPS de celular bajo un alero.
     */
    private function ubicarElPredioSiLoPidio(Request $request, TechnicalOrder $technicalOrder): void
    {
        $modo = $request->input('ubicacion_predio');

        if (!in_array($modo, ['cierre', 'mapa'], true)) {
            return;
        }

        $technicalOrder->refresh()->loadMissing('contract');

        if (!$technicalOrder->puedeUbicarElPredio()) {
            return;
        }

        // DE DÓNDE SALE EL PUNTO.
        //
        // «cierre» es donde estaba el técnico; «mapa» es donde él dice
        // que está la vivienda. La segunda existe porque la primera no
        // siempre sirve: un GPS con poca señal, una orden que se cierra
        // desde la calle, o un edificio donde el punto cae en el
        // vecino. Quien estuvo allí sabe corregirlo mejor que el
        // teléfono.
        if ($modo === 'cierre') {
            if (!$technicalOrder->hasClosingLocation()) {
                return;
            }

            $latitud = (float) $technicalOrder->closing_latitude;
            $longitud = (float) $technicalOrder->closing_longitude;
        } else {
            if (!$request->filled('predio_latitude') || !$request->filled('predio_longitude')) {
                return;
            }

            $latitud = (float) $request->input('predio_latitude');
            $longitud = (float) $request->input('predio_longitude');
        }

        try {
            app(\App\Services\ContractGeolocator::class)->locate(
                $technicalOrder->contract,
                $latitud,
                $longitud,
                // Las dos quedan como «tomada al cerrar una orden en
                // sitio»: lo que distingue este origen de los demás es
                // QUIÉN la puso y CUÁNDO —el técnico, en la visita—, y
                // eso vale igual si la marcó en el mapa estando allí.
                Contract::LOCATION_SOURCE_ORDER,
            );
        } catch (\RuntimeException $e) {
            // Una coordenada que el geolocalizador rechaza no puede
            // tumbar el cierre de un trabajo que ya está hecho. El
            // contrato se queda sin ubicar, que es como estaba.
            Log::warning('No se pudo ubicar el predio desde el cierre de la orden', [
                'orden' => $technicalOrder->id,
                'contrato' => $technicalOrder->contract_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function closingLocationData(Request $request, TechnicalOrder $technicalOrder): array
    {
        if ($technicalOrder->hasClosingLocation()) {
            return [];
        }

        $latitude = $request->filled('closing_latitude') ? (float) $request->input('closing_latitude') : null;
        $longitude = $request->filled('closing_longitude') ? (float) $request->input('closing_longitude') : null;

        if (!Geolocation::isUsable($latitude, $longitude)) {
            return [
                'closing_latitude' => null,
                'closing_longitude' => null,
                'closing_accuracy_m' => null,
                'closing_located_at' => null,
                'closing_location_error' => $request->input('closing_location_error')
                    ?: 'El dispositivo no entregó una ubicación válida',
            ];
        }

        return [
            'closing_latitude' => $latitude,
            'closing_longitude' => $longitude,
            'closing_accuracy_m' => $request->filled('closing_accuracy_m')
                ? (int) $request->input('closing_accuracy_m')
                : null,
            'closing_located_at' => now(),
            'closing_location_error' => null,
        ];
    }

    /**
     * Deja en la bitácora dónde se cerró la orden.
     *
     * El cambio de columnas ya lo audita el sistema por su cuenta, pero
     * en crudo: dos números decimales no le dicen nada a quien revisa.
     * Esta entrada dice lo que importa —a cuántos metros del servicio
     * se cerró— para que se pueda buscar por ello meses después.
     */
    private function auditClosingLocation(TechnicalOrder $technicalOrder): void
    {
        $technicalOrder->loadMissing('contract');
        $check = $technicalOrder->locationCheck();

        app(AuditLogger::class)->action(
            'technical_orders.closed',
            sprintf(
                'Procesó la orden N.º %d del contrato %s. %s',
                $technicalOrder->id,
                $technicalOrder->contract?->numero_visible ?? 'sin contrato',
                $check->isComparable()
                    ? 'Cerrada a ' . $check->humanDistance() . ' de la vivienda'
                    : $check->label(),
            ),
            [
                'orden' => $technicalOrder->id,
                'contrato' => $technicalOrder->contract?->numero_visible,
                'estado_ubicacion' => $check->status,
                'distancia_m' => $check->distanceM,
                'precision_m' => $check->accuracyM,
                'coordenadas' => $technicalOrder->hasClosingLocation()
                    ? $technicalOrder->closing_latitude . ', ' . $technicalOrder->closing_longitude
                    : null,
                'motivo_sin_ubicacion' => $technicalOrder->closing_location_error,
            ],
            $technicalOrder,
            'ordenes',
        );
    }

    /**
     * Guarda la firma del cliente (Data URL PNG) como archivo y
     * devuelve su ruta pública, o null si el dato no es una firma
     * válida.
     */
    private function storeSignature(?string $dataUrl, int $orderId): ?string
    {
        if (!$dataUrl || !preg_match('/^data:image\/(png|jpeg);base64,/', $dataUrl, $m)) {
            return null;
        }

        $base64 = substr($dataUrl, strpos($dataUrl, ',') + 1);
        $binary = base64_decode($base64, true);

        if ($binary === false) {
            return null;
        }

        $extension = $m[1] === 'jpeg' ? 'jpg' : 'png';
        $path = 'technical_orders/signatures/' . $orderId . '_' . time() . '.' . $extension;

        Storage::disk('public')->put($path, $binary);

        return 'storage/' . $path;
    }

    /**
     * Comprobante en PDF de una orden técnica.
     *
     * Sirve como soporte/reporte ante el cliente: incluye los datos
     * del cliente y la orden, el material usado, la solución, los
     * comentarios del técnico y del cliente, las fotos de evidencia y
     * la firma del cliente.
     *
     * Va solo con `auth` (sin check.permission) porque es alcanzable
     * desde dos módulos —el listado de órdenes y el historial del
     * contrato— y el middleware no admite permisos alternativos; el
     * documento solo refleja información que el usuario ya puede ver.
     */
    public function downloadPdf(TechnicalOrder $technicalOrder)
    {
        $technicalOrder->loadMissing([
            'contract.client',
            'contract.plan',
            'assignedUser',
            'createdBy',
            'materials.material',
            'branch',
        ]);

        $pdf = PdfBranding::make('gestisp.technicals_orders.pdf', [
            'order' => $technicalOrder,
            'branch' => $technicalOrder->branch,
            'pdfTitle' => 'Orden de servicio N.º ' . $technicalOrder->id,
            'pdfSubtitle' => 'Estado: ' . $technicalOrder->status,
        ]);

        // stream() lo muestra en el navegador (visualizar); desde el
        // visor el usuario puede descargarlo.
        return $pdf->stream("orden-{$technicalOrder->id}.pdf");
    }

    /**
     * Asigna (o reasigna) un técnico a la orden → estado "Asignada".
     */
    public function update(Request $request, TechnicalOrder $technicalOrder): RedirectResponse
    {
        $request->validate([
            'assigned_user_id' => 'required|exists:users,id',
        ]);

        $technicalOrder->update([
            'user_assigned' => $request->input('assigned_user_id'),
            'status'        => 'Asignada',
        ]);

        // Avisar al técnico: correo, WhatsApp y notificación en el
        // sistema (que alimenta el contador rojo de "Mis Órdenes").
        $tecnico = User::find($request->input('assigned_user_id'));
        $technicalOrder->loadMissing('contract');
        optional($tecnico)->notify(new TechnicalOrderAssignedTechnician($technicalOrder));

        return redirect()->route('technicals_orders.index')
            ->with('success', 'Orden asignada correctamente.');
    }

    /**
     * Exporta las órdenes a Excel (respeta los filtros del request,
     * manejados dentro del export).
     */
    public function export(Request $request)
    {
        return Excel::download(new TechnicalOrdersExport($request), 'ordenes_tecnicas.xlsx');
    }

    /**
     * El almacén personal del técnico ASIGNADO a la orden.
     *
     * POR QUÉ NO VALE `Auth::id()`
     * ----------------------------
     * Porque quien procesa la orden no es siempre el técnico que la
     * ejecutó: la oficina también la cierra. Resolviendo por el usuario
     * de la sesión, el material se descontaba del almacén de quien
     * estuviera logueado — y como `WarehouseController::store()` deja
     * `user_id = Auth::id()` cuando no se elige dueño, el almacén
     * PRINCIPAL queda a nombre de quien lo creó. Resultado: una
     * instalación descargaba del almacén principal y el del técnico
     * seguía cuadrando con material que ya no estaba en la furgoneta.
     *
     * El almacén del que sale el material es el del técnico que hizo el
     * trabajo, lo cierre quien lo cierre.
     *
     * SIN TÉCNICO ASIGNADO NO HAY ALMACÉN. Devuelve null y quien llama
     * decide: la pantalla enseña la lista vacía, y `processOrder`
     * aborta antes de tocar nada.
     */
    private function almacenesDelTecnico(TechnicalOrder $technicalOrder): Collection
    {
        if (!$technicalOrder->user_assigned) {
            return new Collection();
        }

        return Warehouse::where('user_id', $technicalOrder->user_assigned)
            ->orderBy('description')
            ->get();
    }

    /**
     * El almacén del que sale el material de ESTA orden.
     *
     * UN TÉCNICO PUEDE TENER VARIOS
     * -----------------------------
     * La furgoneta y un pequeño stock en casa, por ejemplo. Antes esto
     * devolvía el más antiguo, o sea ADIVINABA: la pantalla enseñaba las
     * existencias de uno y el descuento salía de ese mismo, pero nadie
     * había elegido cuál, y el material se descontaba de donde no era.
     *
     * Con uno solo no se pregunta —sería una pregunta con una única
     * respuesta posible—. Con varios, el formulario obliga a elegir y
     * aquí se comprueba que lo elegido sea SUYO: la petición la puede
     * manipular cualquiera, y sin esta comprobación bastaría con cambiar
     * un número para descontar del almacén de otro.
     */
    private function almacenElegido(TechnicalOrder $technicalOrder, $solicitado): ?Warehouse
    {
        $suyos = $this->almacenesDelTecnico($technicalOrder);

        if ($suyos->isEmpty()) {
            return null;
        }

        if (!$solicitado) {
            // Sin elección solo vale cuando no hay nada que elegir.
            return $suyos->count() === 1 ? $suyos->first() : null;
        }

        return $suyos->firstWhere('id', (int) $solicitado);
    }

    /**
     * Materiales con stock en el almacén de un usuario.
     *
     * Lo usa `myTechnicalOrders()`, que enseña la bandeja de quien mira
     * y no una orden concreta. `show()` NO pasa por aquí: allí hay una
     * orden, y con ella el técnico asignado y la posibilidad de que
     * tenga varios almacenes (ver `almacenElegido`).
     *
     * Con varios se toma el primero por nombre, solo para pintar una
     * bandeja informativa. Nada se descuenta desde ahí.
     */
    private function getTechnicianMaterials(?int $userId): Collection
    {
        $warehouse = $userId
            ? Warehouse::where('user_id', $userId)->orderBy('description')->first()
            : null;

        return $warehouse ? $this->materialesDe($warehouse) : new Collection();
    }

    /**
     * Materiales con stock en UN almacén concreto, con su disponibilidad
     * y sus seriales ya calculados.
     *
     * - Equipos: total = suma de filas (una por serial)
     * - Consumibles: total = cantidad de su fila única
     */
    private function materialesDe(Warehouse $warehouse): Collection
    {
        $materials = Material::whereHas('inventories', function ($query) use ($warehouse) {
            $query->where('warehouse_id', $warehouse->id)
                ->where('quantity', '>', 0);
        })->with(['inventories' => function ($query) use ($warehouse) {
            $query->where('warehouse_id', $warehouse->id);
        }])->get();

        foreach ($materials as $material) {
            $material->total_quantity = $material->is_equipment
                ? $material->inventories->sum('quantity')
                : ($material->inventories->first()->quantity ?? 0);

            // Seriales disponibles (solo equipos). Se incrustan en la
            // vista para que el modal no dependa de una llamada AJAX
            // aparte: así carga al instante y sin problemas de rutas
            // ni de permisos.
            $material->serial_numbers = $material->is_equipment
                ? $material->inventories
                    ->pluck('serial_number')
                    ->filter()
                    ->values()
                    ->all()
                : [];
        }

        return $materials;
    }
}
