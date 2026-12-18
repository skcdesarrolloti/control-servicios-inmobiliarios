<?php

namespace SCM\Support;

final class HistoryLinkMap
{
  /**
   * Campos que, si aparecen en un registro de historial, se convierten en botones.
   *
   * Para agregar uno nuevo:
   * 'campo_en_bd' => ['label' => 'Texto del boton', 'base' => 'https://sitio/ruta/?numero='],
   *
   * El valor del campo se agrega al final de "base" con rawurlencode() (usar url()). Con 'study' => true el enlace es la
   * vista nueva del estudio de aseguradora del panel comercial, firmada (CommercialStudyLink).
   *
   * @return array<string,array{label:string,base:string,study?:bool}>
   */
  public static function idButtons(): array
  {
    $baseUrl = defined('SCM_BASE_URL') ? rtrim((string) SCM_BASE_URL, '/') . '/' : '';
    $correctiveReviewUrl = $baseUrl . 'revision-correctiva.php?numero=';

    return [
      // Tickets
      'id_ticket_cliente' => ['label' => 'Ver caso cliente', 'base' => $baseUrl . '?scm_case='],
      'id_ticket_danos_entrega' => ['label' => 'Ver caso de danos encontrados', 'base' => $baseUrl . '?scm_case='],
      'id_ticket_danos_recibo' => ['label' => 'Ver acta de revision de desocupacion', 'base' => 'https://sucasainmobiliaria.com.co/acta-de-revision-de-desocupacion/?numero='],

      // Revisiones
      'id_revision_preventiva' => ['label' => 'Ver revision preventiva', 'base' => $baseUrl . 'revision-preventiva.php?numero='],
      'id_revision_correctiva' => ['label' => 'Ver revision correctiva', 'base' => $correctiveReviewUrl],
      'id_revision_entrega' => ['label' => 'Ver revision antes de la ocupacion', 'base' => $baseUrl . 'revision-entrega.php?numero='],
      'id_revision_recibo' => ['label' => 'Ver revision antes de la desocupacion', 'base' => $baseUrl . 'revision-recibo.php?numero=', 'receipt' => ReceiptLinks::REVIEW],
      'id_revision_sp' => ['label' => 'Ver revision de servicios publicos', 'base' => $baseUrl . 'revision-servicios-publicos.php?numero='],
      'id_revision_servicios_publicos' => ['label' => 'Ver revision de servicios publicos', 'base' => $baseUrl . 'revision-servicios-publicos.php?numero='],

      // Inmueble / inventario
      'id_inmueble' => ['label' => 'Ver inmueble en web', 'base' => 'https://sucasainmobiliaria.com.co/inmuebles/inmueble-'],
      'id_inventario' => ['label' => 'Ver inventario inmueble', 'base' => $baseUrl . 'inventario.php?numero='],

      // Cotizaciones
      'id_cotizacion_mantenimiento' => ['label' => 'Ver cotizacion de mantenimiento', 'base' => 'cotizacion-mantenimiento.php?numero='],
      'id_cotizacion_comercial' => ['label' => 'Ver cotizacion de inmuebles', 'base' => 'https://sucasainmobiliaria.com.co/cotizacion-de-inmuebles/?numero='],

      // Actas
      'id_acta_satisfaccion' => ['label' => 'Ver acta de satisfaccion', 'base' => 'https://sucasainmobiliaria.com.co/acta-de-satisfaccion/?numero='],
      'id_acta_entrega' => ['label' => 'Ver acta de entrega', 'base' => $baseUrl . 'acta-entrega.php?numero='],
      'id_acta_recibo' => ['label' => 'Ver acta de recibo', 'base' => $baseUrl . 'acta-recibo.php?numero=', 'receipt' => ReceiptLinks::ACT],
      'id_acta_revision' => ['label' => 'Ver acta de revision antes de la desocupacion', 'base' => $baseUrl . 'acta-revision-desocupacion.php?numero=', 'receipt' => ReceiptLinks::REVIEW_ACT],
      'id_acta_revision_notificacion' => ['label' => 'Ver acta de notificacion de ingreso', 'base' => 'https://sucasainmobiliaria.com.co/acta-de-notificacion-de-ingreso/?numero='],
      'id_acta_revision_desocupacion' => ['label' => 'Ver acta de revision antes de la desocupacion', 'base' => $baseUrl . 'acta-revision-desocupacion.php?numero=', 'receipt' => ReceiptLinks::REVIEW_ACT],

      // Contratos / ordenes / cierres
      'id_contrato' => ['label' => 'Ver contrato de mandato', 'base' => 'https://sucasainmobiliaria.com.co/contrato-de-mandato/?numero='],
      'contrato' => ['label' => 'Ver contrato de mandato', 'base' => 'https://sucasainmobiliaria.com.co/contrato-de-mandato/?numero='],
      'id_contrato_mandato' => ['label' => 'Ver contrato de mandato', 'base' => 'https://sucasainmobiliaria.com.co/contrato-de-mandato/?numero='],
      'id_orden' => ['label' => 'Ver orden', 'base' => 'https://sucasainmobiliaria.com.co/orden/?numero='],
      'id_cierre' => ['label' => 'Ver hoja de cierre', 'base' => $baseUrl . 'hoja-cierre-ver.php?numero='],
      'id_hoja_cierre' => ['label' => 'Ver hoja de cierre', 'base' => $baseUrl . 'hoja-cierre-ver.php?numero='],

      // Aseguradora
      'id_estudio_aseguradora' => ['label' => 'Ver estudio aseguradora', 'base' => CommercialTaskLink::base() . '/estudio.php?e=', 'study' => true],
    ];
  }

  /** Enlace del botón para un valor del campo; vacío si no aplica. @param array{label?:string,base?:string,study?:bool} $meta */
  public static function url(array $meta, string $id): string
  {
    $id = trim($id);
    if (!empty($meta['receipt'])) {
      // Vistas nativas del recibo, con enlace firmado (abren también sin sesión).
      return preg_match('/^[1-9][0-9]{0,17}$/D', $id) === 1 ? ReceiptLinks::signed((string) $meta['receipt'], (int) $id) : '';
    }
    if (!empty($meta['study'])) {
      return preg_match('/^[1-9][0-9]{0,17}$/D', $id) === 1 ? CommercialStudyLink::url((int) $id) : '';
    }
    $base = trim((string) ($meta['base'] ?? ''));
    return $base !== '' && $id !== '' ? $base . rawurlencode($id) : '';
  }
}
