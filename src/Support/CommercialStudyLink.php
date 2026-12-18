<?php

declare(strict_types=1);

namespace SCM\Support;

/**
 * Vista nueva del estudio de aseguradora en el panel comercial (control-servicios-comerciales, public/estudio.php), que
 * reemplaza /estudio-aseguradora/ de WordPress. «Documentos para entrega» del caso la abre cuando el caso no tiene
 * anexos_entrega (estudios hechos antes del panel comercial o creados sin su página de documentos).
 *
 * La firma es copia de SCM\Support\PublicStudyAccess::reference del panel comercial (`public_study_v1|id|expira`, vence
 * en 365 días) y debe quedar igual. Se firma con COMMERCIAL_APP_SECRET o, si no se configura, con APP_SECRET: los dos
 * paneles deben usar el mismo valor (como CommercialTaskLink).
 */
final class CommercialStudyLink
{
  private const TTL = 365 * 86400;

  public static function url(int $id): string
  {
    if ($id < 1) return '';
    $expires = time() + self::TTL;
    return CommercialTaskLink::base() . '/estudio.php?e=' . $id . '.' . $expires . '.' . hash_hmac('sha256', 'public_study_v1|' . $id . '|' . $expires, self::secret());
  }

  private static function secret(): string
  {
    $secret = defined('SCM_COMMERCIAL_SECRET') ? (string) SCM_COMMERCIAL_SECRET : '';
    return $secret !== '' ? $secret : (string) SCM_APP_SECRET;
  }
}
