<?php

use Laravolt\Avatar\Avatar;

class Episciences_View_Helper_GetAvatar extends Zend_View_Helper_Abstract
{

    /**
     * Random background colors
     * @var string[]
     */
    protected static array $_defaultBackgroundColors = [
        '#f44336', '#E91E63', '#9C27B0', '#673AB7',
        '#3F51B5', '#2196F3', '#03A9F4', '#00BCD4',
        '#009688', '#4CAF50', '#8BC34A', '#CDDC39',
        '#FFC107', '#FF9800', '#FF5722', '#FF6347',
        '#FF4500', '#FF7F50', '#FE1B00', '#BF3030',
        '#FF5E4D', '#D90115', '#F7230C', '#1E7FCB',
        '#689D71', '#DD985C', '#3A8EBA', '#175732',
        '#CC5500', '#708D23', '#048B9A', '#11aa33',
        '#009527', '#ff17b6', '#f89406', '#ca6d00',
        '#dd2222', '#0677bf', '#007cba', '#004876',
        '#5627a8'];

    /**
     * @param $stringToMakeAvatar
     * @param string|null $backgroundColor Hex color code without # (e.g., 'FFC107')
     * @return string
     */
    public static function asSvg($stringToMakeAvatar, ?string $backgroundColor = null): string
    {
        // Use custom color if provided and well formed (3 or 6 hex digits, leading # tolerated),
        // otherwise use default palette
        $hexColor = $backgroundColor !== null ? ltrim($backgroundColor, '#') : '';
        $backgrounds = preg_match('/^(?:[0-9a-fA-F]{3}){1,2}$/D', $hexColor)
            ? ['#' . $hexColor]
            : self::$_defaultBackgroundColors;

        // The initials are written as text in the SVG: drop the markup characters
        // (quotes are harmless in a text node, so names like O'Brien keep their initials)
        // and the control characters that are not allowed in XML 1.0
        $stringToMakeAvatar = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string)$stringToMakeAvatar);
        // U+FFFE and U+FFFF are not allowed in XML 1.0 either (left as is if the string is not valid UTF-8)
        $stringToMakeAvatar = preg_replace('/[\x{FFFE}\x{FFFF}]/u', '', $stringToMakeAvatar) ?? $stringToMakeAvatar;
        $stringToMakeAvatar = trim(str_replace(['<', '>', '&'], '', $stringToMakeAvatar));
        if ($stringToMakeAvatar === '') {
            $stringToMakeAvatar = '?';
        }

        $avatar = new Avatar([
            'shape' => 'circle', 'theme' => 'colorful', 'width' => 34, 'height' => 34, 'fontSize' => 16, 'backgrounds' => $backgrounds]);

        return $avatar->create($stringToMakeAvatar)->setFontFamily('Helvetica')->toSvg();

    }


    /**
     * @param $stringToMakeAvatar
     * @param $paperStatus
     * @return string
     */
    public static function asPaperStatusSvg($stringToMakeAvatar, $paperStatus): string
    {


        if (!array_key_exists((int)$paperStatus, self::getPaperStatusColors())) {
            return '404.svg';
        }

        $backgroundColor = [self::getPaperStatusColors()[(int)$paperStatus]];

        try {
            $lang = Zend_Registry::get('lang');
        } catch (Zend_Exception $exception) {
            $lang = 'en';
        }

        // Sanitize $lang to prevent path traversal via malformed registry value
        $lang = preg_replace('/[^a-z]/', '', strtolower($lang)) ?: 'en';

        $paperStatusAvatarDir = REVIEW_PUBLIC_PATH . 'paper-status';

        if (!is_dir($paperStatusAvatarDir)) {
            if (!mkdir($paperStatusAvatarDir)) {
                trigger_error(sprintf('Directory "%s" was not created', $paperStatusAvatarDir), E_USER_WARNING);
                return '404.svg';
            }
        }

        // Cast to int to prevent path traversal via a crafted $paperStatus value
        // The label and the colours are part of the name: the file is written again when one of them changes
        $textColor = self::getPaperStatusTextColor((int)$paperStatus);
        $contentHash = substr(hash('sha256', $stringToMakeAvatar . '|' . $backgroundColor[0] . '|' . $textColor), 0, 8);
        $paperStatusAvatarFileName = (int)$paperStatus . '.' . $lang . '.' . $contentHash . '.svg';
        $paperStatusAvatarFileNamePath = $paperStatusAvatarDir . '/' . $paperStatusAvatarFileName;

        if (!is_readable($paperStatusAvatarFileNamePath)) {

            $options = ['shape' => 'square', 'chars' => 3, 'theme' => 'colorful', 'width' => 30, 'height' => 30, 'fontSize' => 14,
                'backgrounds' => $backgroundColor,
                'foregrounds' => [$textColor]
            ];


            $avatar = new Avatar($options);

            $data = $avatar->create($stringToMakeAvatar)->setFontFamily('Helvetica')->toSvg();
            file_put_contents($paperStatusAvatarFileNamePath, $data);
        }

        return '/public/' . 'paper-status' . '/' . $paperStatusAvatarFileName;


    }

    /**
     * Text colour on the colour of a status: white, or black when white has a contrast below 4.5:1 (WCAG 2.1 AA).
     * Same rule for the badges: sass/components/_paper-status-colors.scss
     */
    public static function getPaperStatusTextColor(int $paperStatus): string
    {
        $hex = ltrim((string)(self::getPaperStatusColors()[$paperStatus] ?? '#000000'), '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        $luminance = 0.0;

        foreach ([0.2126, 0.7152, 0.0722] as $index => $weight) {
            $value = hexdec(substr($hex, $index * 2, 2)) / 255;
            $luminance += $weight * ($value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4);
        }

        return 1.05 / ($luminance + 0.05) < 4.5 ? '#000000' : '#FFFFFF';
    }

    /**
     * @return array
     */
    public static function getPaperStatusColors(): array
    {
        $paperStatus[0] = '#aaa';
        $paperStatus[1] = '#666';
        $paperStatus[2] = '#333';
        $paperStatus[3] = '#004876';
        $paperStatus[4] = '#9d0';
        $paperStatus[5] = '#FE1B00';
        $paperStatus[6] = '#d22';
        $paperStatus[7] = '#f8e806';
        $paperStatus[8] = '#f89406';
        $paperStatus[9] = '#ca6d00';
        $paperStatus[10] = '#FF4500';
        $paperStatus[11] = '#ff7f50';
        $paperStatus[12] = '#D90115';
        $paperStatus[13] = '#F7230C';
        $paperStatus[14] = '#1E7FCB';
        $paperStatus[15] = '#f89406';
        $paperStatus[16] = '#009527';
        $paperStatus[17] = '#ff6347';
        $paperStatus[18] = '#DD985C';
        $paperStatus[19] = '#3A8EBA';
        $paperStatus[20] = '#175732';
        $paperStatus[21] = '#c50';
        $paperStatus[22] = '#708D23';
        $paperStatus[23] = '#689D71';
        $paperStatus[24] = '#048B9A';
        $paperStatus[25] =  $paperStatus[4];
        $paperStatus[26] =  $paperStatus[4];
        $paperStatus[27] =  $paperStatus[4];
        $paperStatus[28] =  $paperStatus[4];
        $paperStatus[29] =  $paperStatus[4];
        $paperStatus[30] =  $paperStatus[4];
        $paperStatus[31] =  $paperStatus[4];
        $paperStatus[32] =  $paperStatus[20];
        $paperStatus[33] =  $paperStatus[23];

        return $paperStatus;
    }


}