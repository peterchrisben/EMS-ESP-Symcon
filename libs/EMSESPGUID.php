<?php

declare(strict_types=1);

/** GUIDs of the modules and of the data flow between gateway and areas. */
final class EMSESPGUID
{
    public const GATEWAY = '{6E9E382F-A3D1-48B2-8D47-C673ED92BE9B}';
    public const AREA = '{EDF8C266-A6E2-4144-94D2-E099CAABADF3}';
    public const CONFIGURATOR = '{4D7C97C8-22CF-4D92-ABD0-64C124D79919}';

    /** Gateway → areas and configurator (values of an area, "names changed"). */
    public const TO_AREA = '{D1926CDC-D2E8-4B81-B257-D84F09179716}';
    /** Areas and configurator → gateway (ask for data, send a command, take over old variables). */
    public const TO_GATEWAY = '{DB13D127-17EE-4FC9-B17F-B2F0F61509AC}';

    public const MQTT_SERVER = '{C6D2AEB3-6E1F-4B2E-8E69-3A1A00246850}';
    public const MQTT_TX = '{043EA491-0325-4ADD-8FC2-A30C8EEB4D3F}';
    public const MQTT_RX = '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}';
    public const ARCHIVE = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
}
